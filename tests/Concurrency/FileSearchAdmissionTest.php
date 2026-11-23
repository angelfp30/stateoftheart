<?php

use App\Actions\CreateAnalysisRun;
use App\Actions\RequestFileSearchPreparation;
use App\Enums\FileSearchOperationState;
use App\Models\FileSearchOperation;
use App\Models\FileSearchProviderControl;
use App\Models\RunFileSearch;
use App\Models\User;
use App\Services\Analysis\AnalysisConfiguration;
use App\Services\FileSearch\FileSearchAdmission;
use App\Services\FileSearch\FileSearchCoordinationException;
use App\Services\FileSearch\FileSearchProviderLease;
use App\Services\FileSearch\FileSearchProviderLock;
use App\Services\FileSearch\OperationalPolicy;
use App\Support\TestingDatabaseGuard;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Support\AnalysisRunFixtures;
use Tests\Support\FileSearchFixtures;
use Tests\Support\FileSearchOperationalFixtures;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(DatabaseMigrations::class);

beforeEach(function () {
    TestingDatabaseGuard::assertSafe(app());
    Storage::fake('documents', ['throw' => true]);
    Bus::fake();
    Http::preventStrayRequests();
});

afterEach(function () {
    Http::assertNothingSent();
});

function c3Preparation(string $key = 'projects/123456789012', array $overrides = []): RunFileSearch
{
    $policy = array_replace(FileSearchOperationalFixtures::policy(), $overrides);
    config(['file_search.provider_project_key' => $key, 'file_search.operational_policy' => $policy]);
    $project = AnalysisRunFixtures::project();
    $configuration = AnalysisConfiguration::defaults(2);
    $configuration['indexing_enabled'] = true;
    $run = app(CreateAnalysisRun::class)->handle($project->user, $project, AnalysisRunFixtures::ids($project), (string) Str::uuid(), $configuration);

    return app(RequestFileSearchPreparation::class)->handle($project->user, $run);
}

function c3Configure(RunFileSearch $preparation): void
{
    config(['file_search.provider_project_key' => $preparation->getAttribute('provider_project_key'), 'file_search.operational_policy' => OperationalPolicy::validate($preparation->execution_policy_snapshot)]);
}

function c3Failure(Closure $operation, string $reason): void
{
    try {
        $operation();
        test()->fail('Coordination should have rejected this operation.');
    } catch (FileSearchCoordinationException $exception) {
        expect($exception->reason)->toBe($reason)->and($exception->getPrevious())->toBeNull();
    }
}

function c3Expire(RunFileSearch $preparation): void
{
    DB::table('run_file_search')->where('run_id', $preparation->run_id)->update(['lease_expires_at' => DB::raw("requested_at + interval '1 microsecond'")]);
}

test('claim is durable and release reuses the same reserved prepared root with a fresh token', function () {
    $preparation = c3Preparation();
    $owner = $preparation->run->project->user;
    $admission = app(FileSearchAdmission::class);
    app(FileSearchProviderLock::class)->exclusive($preparation->getAttribute('provider_project_key'), function ($lease) use ($preparation, $owner, $admission) {
        $claim = $admission->claim($owner, $preparation->run_id, $lease);
        $root = FileSearchOperation::findOrFail($claim->intentId)->getRawOriginal();
        $oldToken = $preparation->fresh()->getAttribute('lease_token');
        expect(DB::transactionLevel())->toBe(0)->and(FileSearchOperation::count())->toBe(1)
            ->and($root['state'])->toBe('prepared')->and($root['reported_tokens'])->toBeNull()
            ->and($root['reserved_usd'])->toBeNull()->and($root['estimated_usd'])->toBeNull();
        $admission->verify($owner, $claim, $lease);
        $admission->release($owner, $claim, $lease);
        expect($preparation->fresh()->getAttribute('lease_token'))->toBeNull()
            ->and(FileSearchProviderControl::first()->getAttribute('busy_token'))->toBeNull();
        $second = $admission->claim($owner, $preparation->run_id, $lease);
        expect($second->intentId)->toBe($claim->intentId)
            ->and($preparation->fresh()->getAttribute('lease_token'))->not->toBe($oldToken)
            ->and(FileSearchOperation::findOrFail($claim->intentId)->getRawOriginal())->toBe($root);
        c3Failure(fn () => $admission->release($owner, $claim, $lease), 'stale_claim');
        $admission->verify($owner, $second, $lease);
        $admission->release($owner, $second, $lease);
    });
});

test('barrier requires explicit testing authorization and persists without invoking a gateway', function () {
    $preparation = c3Preparation();
    $owner = $preparation->run->project->user;
    $admission = app(FileSearchAdmission::class);
    app(FileSearchProviderLock::class)->exclusive($preparation->getAttribute('provider_project_key'), function ($lease) use ($preparation, $owner, $admission) {
        $claim = $admission->claim($owner, $preparation->run_id, $lease);
        c3Failure(fn () => $admission->recordDispatchBarrier($owner, $claim, $lease), 'dispatch_not_authorized');
        config(['file_search.allow_real' => true]);
        c3Failure(fn () => $admission->recordDispatchBarrier($owner, $claim, $lease, authorized: true), 'dispatch_not_authorized');
        config(['file_search.allow_real' => false]);
        $this->app->instance('env', 'local');
        try {
            c3Failure(fn () => $admission->recordDispatchBarrier($owner, $claim, $lease, authorized: true), 'dispatch_not_authorized');
        } finally {
            $this->app->instance('env', 'testing');
        }
        $admission->recordDispatchBarrier($owner, $claim, $lease, authorized: true);
        $admission->verify($owner, $claim, $lease);
        expect(FileSearchOperation::count())->toBe(2)
            ->and(FileSearchOperation::where('state', 'dispatched')->count())->toBe(1)
            ->and($preparation->fresh()->remote_store_name)->toBeNull()
            ->and(FileSearchProviderControl::first()->getAttribute('next_request_at'))->not->toBeNull();
        c3Failure(fn () => $admission->release($owner, $claim, $lease), 'outcome_unresolved');
        DB::table('file_search_provider_controls')->update(['next_request_at' => null]);
        c3Failure(fn () => $admission->recordDispatchBarrier($owner, $claim, $lease, authorized: true), 'already_dispatched');
        c3Expire($preparation);
        c3Failure(fn () => $admission->claim($owner, $preparation->run_id, $lease), 'permit_occupied');
        expect(FileSearchOperation::count())->toBe(2)->and($preparation->fresh()->getAttribute('lease_token'))->not->toBeNull();
    });
});

test('lease expiration uses postgresql instead of the php clock and never steals occupied work', function () {
    $preparation = c3Preparation();
    $owner = $preparation->run->project->user;
    $admission = app(FileSearchAdmission::class);
    app(FileSearchProviderLock::class)->exclusive($preparation->getAttribute('provider_project_key'), function ($lease) use ($preparation, $owner, $admission) {
        $claim = $admission->claim($owner, $preparation->run_id, $lease);
        $this->travel(1)->days();
        $admission->verify($owner, $claim, $lease);
        $this->travelBack();
        c3Expire($preparation);
        c3Failure(fn () => $admission->verify($owner, $claim, $lease), 'stale_claim');
        c3Failure(fn () => $admission->release($owner, $claim, $lease), 'stale_claim');
        c3Failure(fn () => $admission->recordDispatchBarrier($owner, $claim, $lease, authorized: true), 'stale_claim');
        c3Failure(fn () => app(FileSearchProviderLock::class)->acquire($preparation->getAttribute('provider_project_key')), 'provider_busy');
    });
    app(FileSearchProviderLock::class)->exclusive($preparation->getAttribute('provider_project_key'), function ($lease) use ($preparation, $owner, $admission) {
        c3Failure(fn () => $admission->claim($owner, $preparation->run_id, $lease), 'permit_occupied');
    });
});

test('separate preparations share occupancy while different provider scopes remain independent', function () {
    $first = c3Preparation();
    $second = c3Preparation();
    $different = c3Preparation('projects/987654321098');
    $admission = app(FileSearchAdmission::class);
    $locks = app(FileSearchProviderLock::class);
    c3Configure($first);
    $locks->exclusive($first->getAttribute('provider_project_key'), function ($lease) use ($first, $second, $different, $admission, $locks) {
        $claim = $admission->claim($first->run->project->user, $first->run_id, $lease);
        c3Failure(fn () => $admission->claim($second->run->project->user, $second->run_id, $lease), 'permit_occupied');
        c3Configure($different);
        $locks->exclusive($different->getAttribute('provider_project_key'), function ($otherLease) use ($different, $admission) {
            $otherClaim = $admission->claim($different->run->project->user, $different->run_id, $otherLease);
            $admission->release($different->run->project->user, $otherClaim, $otherLease);
        });
        c3Configure($first);
        $admission->release($first->run->project->user, $claim, $lease);
        $secondClaim = $admission->claim($second->run->project->user, $second->run_id, $lease);
        $admission->release($second->run->project->user, $secondClaim, $lease);
    });
    expect(FileSearchOperation::count())->toBe(3);
});

test('physical ownership cannot be reused recursively forged or used after release', function () {
    $preparation = c3Preparation();
    $locks = app(FileSearchProviderLock::class);
    $admission = app(FileSearchAdmission::class);
    $lease = $locks->acquire($preparation->getAttribute('provider_project_key'));
    try {
        c3Failure(fn () => (new FileSearchProviderLock)->acquire($preparation->getAttribute('provider_project_key')), 'provider_busy');
        $claim = $admission->claim($preparation->run->project->user, $preparation->run_id, $lease);
    } finally {
        $lease->release();
    }
    c3Failure(fn () => $admission->verify($preparation->run->project->user, $claim, $lease), 'physical_lock_required');
    $locks->exclusive($preparation->getAttribute('provider_project_key'), function ($current) use ($preparation, $admission, $claim) {
        $forged = new FileSearchProviderLease(fopen('php://temp', 'w+b'), 'fake', new stdClass, static fn () => null);
        try {
            c3Failure(fn () => $admission->verify($preparation->run->project->user, $claim, $forged), 'physical_lock_required');
            $admission->release($preparation->run->project->user, $claim, $current);
        } finally {
            $forged->release();
        }
    });
});

test('claim checks owner configuration eligibility pause and pacing before recording an intent', function (string $case) {
    $preparation = c3Preparation();
    $owner = $preparation->run->project->user;
    $reason = match ($case) {
        'owner' => 'not_authorized', 'capacity' => 'transaction_failed', 'request' => 'configuration',
        'pause' => 'provider_paused', 'pacing' => 'rate_limited', 'window' => 'preparation_expired',
        default => 'ineligible',
    };
    if ($case === 'owner') {
        $owner = User::factory()->create();
    } elseif ($case === 'capacity') {
        config(['file_search.operational_policy' => OperationalPolicy::defaults()]);
    } elseif ($case === 'request') {
        $preparation->forceFill(['next_action_at' => null])->save();
    } elseif ($case === 'pause') {
        FileSearchProviderControl::first()->forceFill(['pause_code' => 'uncertain_create_store'])->save();
    } elseif ($case === 'pacing') {
        FileSearchProviderControl::first()->forceFill(['next_request_at' => now()->addMinute()])->save();
    } elseif ($case === 'window') {
        DB::table('run_file_search')->where('run_id', $preparation->run_id)->update([
            'requested_at' => DB::raw("created_at - interval '2 hours'"),
            'created_at' => DB::raw("created_at - interval '2 hours'"),
        ]);
    } else {
        DB::table('run_file_search_documents')->where('run_id', $preparation->run_id)->update(['status' => 'uploading']);
    }
    app(FileSearchProviderLock::class)->exclusive($preparation->getAttribute('provider_project_key'), function ($lease) use ($owner, $preparation, $reason) {
        c3Failure(fn () => app(FileSearchAdmission::class)->claim($owner, $preparation->run_id, $lease), $reason);
    });
    expect(FileSearchOperation::count())->toBe(0)->and($preparation->fresh()->getAttribute('lease_token'))->toBeNull();
})->with(['owner', 'capacity', 'request', 'pause', 'pacing', 'window', 'documents']);

test('capacity counts outstanding prepared reservations and preserves the cleanup margin', function () {
    $overrides = ['max_requests_per_window' => 3, 'max_requests_per_preparation' => 1, 'cleanup_request_reserve' => 2, 'max_polls_per_document' => 1, 'max_pages_per_verification' => 1];
    $first = c3Preparation(overrides: $overrides);
    $second = c3Preparation(overrides: $overrides);
    $admission = app(FileSearchAdmission::class);
    app(FileSearchProviderLock::class)->exclusive($first->getAttribute('provider_project_key'), function ($lease) use ($first, $second, $admission) {
        $claim = $admission->claim($first->run->project->user, $first->run_id, $lease);
        $admission->release($first->run->project->user, $claim, $lease);
        c3Failure(fn () => $admission->claim($second->run->project->user, $second->run_id, $lease), 'capacity');
        $reclaimed = $admission->claim($first->run->project->user, $first->run_id, $lease);
        $admission->release($first->run->project->user, $reclaimed, $lease);
    });
    expect(FileSearchOperation::count())->toBe(1);
});

test('capacity distinguishes rejected local reservations from potentially sent and closed requests', function (string $case) {
    $overrides = ['max_requests_per_window' => 3, 'max_requests_per_preparation' => 1, 'cleanup_request_reserve' => 2, 'max_polls_per_document' => 1, 'max_pages_per_verification' => 1];
    $previous = c3Preparation(overrides: $overrides);
    $next = c3Preparation(overrides: $overrides);
    $root = FileSearchFixtures::intent($previous);
    if ($case !== 'local_rejection') {
        FileSearchFixtures::observe($root, FileSearchOperationState::Dispatched);
    }
    if (! in_array($case, ['open_dispatch', 'old_open'])) {
        FileSearchFixtures::observe($root, FileSearchOperationState::Rejected);
    }
    if (in_array($case, ['old_closed', 'old_open'])) {
        DB::table('file_search_operations')->where('run_id', $previous->run_id)->update(['created_at' => DB::raw("created_at - interval '2 hours'")]);
    }
    app(FileSearchProviderLock::class)->exclusive($next->getAttribute('provider_project_key'), function ($lease) use ($next, $case) {
        $admission = app(FileSearchAdmission::class);
        if (in_array($case, ['open_dispatch', 'recent_closed', 'old_open'])) {
            c3Failure(fn () => $admission->claim($next->run->project->user, $next->run_id, $lease), 'capacity');
        } else {
            $claim = $admission->claim($next->run->project->user, $next->run_id, $lease);
            $admission->release($next->run->project->user, $claim, $lease);
            expect($claim->runId)->toBe($next->run_id);
        }
    });
})->with(['local_rejection', 'open_dispatch', 'recent_closed', 'old_closed', 'old_open']);

test('many observations of a closed request consume only one unit of shared capacity', function () {
    $overrides = ['max_requests_per_window' => 4, 'max_requests_per_preparation' => 1, 'cleanup_request_reserve' => 2, 'max_polls_per_document' => 1, 'max_pages_per_verification' => 1];
    $previous = c3Preparation(overrides: $overrides);
    $next = c3Preparation(overrides: $overrides);
    $intent = FileSearchFixtures::intent($previous);
    foreach (['dispatched', 'uncertain', 'awaiting_remote', 'uncertain', 'confirmed'] as $state) {
        FileSearchFixtures::observe($intent, FileSearchOperationState::from($state));
    }
    app(FileSearchProviderLock::class)->exclusive($next->getAttribute('provider_project_key'), function ($lease) use ($next) {
        $admission = app(FileSearchAdmission::class);
        $claim = $admission->claim($next->run->project->user, $next->run_id, $lease);
        $admission->release($next->run->project->user, $claim, $lease);
    });
    expect(FileSearchOperation::count())->toBe(7);
});

test('a pause added between claim and barrier blocks dispatch without silently lifting an expired pause', function () {
    $preparation = c3Preparation();
    app(FileSearchProviderLock::class)->exclusive($preparation->getAttribute('provider_project_key'), function ($lease) use ($preparation) {
        $admission = app(FileSearchAdmission::class);
        $owner = $preparation->run->project->user;
        $claim = $admission->claim($owner, $preparation->run_id, $lease);
        DB::table('file_search_provider_controls')->update(['pause_code' => 'uncertain_create_store', 'paused_until' => DB::raw("created_at + interval '1 microsecond'")]);
        c3Failure(fn () => $admission->recordDispatchBarrier($owner, $claim, $lease, authorized: true), 'provider_paused');
        $admission->release($owner, $claim, $lease);
        expect(FileSearchProviderControl::first()->getAttribute('pause_code'))->toBe('uncertain_create_store')
            ->and(FileSearchOperation::count())->toBe(1);
    });
});

test('possession lost while recording the barrier rolls the entire barrier transaction back', function () {
    $preparation = c3Preparation();
    app(FileSearchProviderLock::class)->exclusive($preparation->getAttribute('provider_project_key'), function ($lease) use ($preparation) {
        $admission = app(FileSearchAdmission::class);
        $owner = $preparation->run->project->user;
        $claim = $admission->claim($owner, $preparation->run_id, $lease);
        $attributes = $preparation->fresh()->getRawOriginal();
        FileSearchOperation::created(static function ($operation) {
            if ($operation->state->value === 'dispatched') {
                DB::table('file_search_provider_controls')->update(['busy_run_id' => null, 'busy_intent_id' => null, 'busy_token' => null, 'busy_since' => null]);
            }
        });
        try {
            c3Failure(fn () => $admission->recordDispatchBarrier($owner, $claim, $lease, authorized: true), 'stale_claim');
        } finally {
            Event::forget('eloquent.created: '.FileSearchOperation::class);
        }
        expect(FileSearchOperation::count())->toBe(1)->and($preparation->fresh()->getRawOriginal())->toBe($attributes);
        $admission->verify($owner, $claim, $lease);
        $admission->release($owner, $claim, $lease);
    });
});

test('expired lease during barrier persistence is rejected before commit', function () {
    $preparation = c3Preparation();
    app(FileSearchProviderLock::class)->exclusive($preparation->getAttribute('provider_project_key'), function ($lease) use ($preparation) {
        $admission = app(FileSearchAdmission::class);
        $owner = $preparation->run->project->user;
        $claim = $admission->claim($owner, $preparation->run_id, $lease);
        FileSearchOperation::created(static function ($operation) use ($preparation) {
            if ($operation->state->value === 'dispatched') {
                c3Expire($preparation);
            }
        });
        try {
            c3Failure(fn () => $admission->recordDispatchBarrier($owner, $claim, $lease, authorized: true), 'stale_claim');
        } finally {
            Event::forget('eloquent.created: '.FileSearchOperation::class);
        }
        expect(FileSearchOperation::count())->toBe(1)->and(FileSearchProviderControl::first()->getAttribute('next_request_at'))->toBeNull();
        $admission->release($owner, $claim, $lease);
    });
});

test('outer transactions are refused and row lock waits are bounded without leaking transaction configuration', function () {
    $preparation = c3Preparation();
    $settings = config('database.connections.pgsql');
    TestingDatabaseGuard::assertConfiguration('testing', 'pgsql', $settings, false);
    $connection = DB::build($settings);
    TestingDatabaseGuard::assertIdentity($connection->selectOne('select current_database() as name')->name);
    $originalTimeout = DB::selectOne("select current_setting('lock_timeout') as timeout")->timeout;
    $locks = app(FileSearchProviderLock::class);
    try {
        $locks->exclusive($preparation->getAttribute('provider_project_key'), function ($lease) use ($preparation, $connection) {
            DB::beginTransaction();
            try {
                c3Failure(fn () => app(FileSearchAdmission::class)->claim($preparation->run->project->user, $preparation->run_id, $lease), 'independent_transaction_required');
                c3Failure(fn () => app(FileSearchProviderLock::class)->acquire('projects/456'), 'independent_transaction_required');
            } finally {
                DB::rollBack();
            }
            $connection->beginTransaction();
            try {
                $connection->table('file_search_provider_controls')->lockForUpdate()->first();
                c3Failure(fn () => app(FileSearchAdmission::class)->claim($preparation->run->project->user, $preparation->run_id, $lease), 'transaction_failed');
            } finally {
                $connection->rollBack();
            }
            expect(FileSearchOperation::count())->toBe(0);
            $admission = app(FileSearchAdmission::class);
            $claim = $admission->claim($preparation->run->project->user, $preparation->run_id, $lease);
            $admission->release($preparation->run->project->user, $claim, $lease);
        });
        expect(DB::selectOne("select current_setting('lock_timeout') as timeout")->timeout)->toBe($originalTimeout);
    } finally {
        $connection->disconnect();
    }
});

test('claim rollback is atomic and exceptions never retain bindings or ownership tokens', function () {
    $preparation = c3Preparation();
    $original = $preparation->fresh()->getRawOriginal();
    FileSearchProviderControl::updating(static function ($control) {
        if ($control->isDirty('busy_token')) {
            throw new RuntimeException('Synthetic-sensitive-value '.$control->getAttribute('busy_token'));
        }
    });
    try {
        app(FileSearchProviderLock::class)->exclusive($preparation->getAttribute('provider_project_key'), function ($lease) use ($preparation) {
            c3Failure(fn () => app(FileSearchAdmission::class)->claim($preparation->run->project->user, $preparation->run_id, $lease), 'transaction_failed');
        });
    } finally {
        Event::forget('eloquent.updating: '.FileSearchProviderControl::class);
    }
    expect(FileSearchOperation::count())->toBe(0)->and($preparation->fresh()->getRawOriginal())->toBe($original)
        ->and(FileSearchProviderControl::first()->getAttribute('busy_token'))->toBeNull();
});

test('failed barrier transaction retains only prepared intent and never returns authorization', function () {
    $preparation = c3Preparation();
    app(FileSearchProviderLock::class)->exclusive($preparation->getAttribute('provider_project_key'), function ($lease) use ($preparation) {
        $admission = app(FileSearchAdmission::class);
        $owner = $preparation->run->project->user;
        $claim = $admission->claim($owner, $preparation->run_id, $lease);
        FileSearchOperation::created(static function ($operation) {
            if ($operation->state->value === 'dispatched') {
                throw new RuntimeException('synthetic barrier rollback');
            }
        });
        try {
            c3Failure(fn () => $admission->recordDispatchBarrier($owner, $claim, $lease, authorized: true), 'transaction_failed');
        } finally {
            Event::forget('eloquent.created: '.FileSearchOperation::class);
        }
        expect(FileSearchOperation::count())->toBe(1)->and(FileSearchProviderControl::first()->getAttribute('next_request_at'))->toBeNull();
        $admission->recordDispatchBarrier($owner, $claim, $lease, authorized: true);
        expect(FileSearchOperation::count())->toBe(2);
    });
});

test('independent connections observe prepared commit before barrier and barrier only after commit', function () {
    $preparation = c3Preparation();
    $settings = config('database.connections.pgsql');
    TestingDatabaseGuard::assertConfiguration('testing', 'pgsql', $settings, false);
    $connection = DB::build($settings);
    TestingDatabaseGuard::assertIdentity($connection->selectOne('select current_database() as name')->name);
    try {
        app(FileSearchProviderLock::class)->exclusive($preparation->getAttribute('provider_project_key'), function ($lease) use ($preparation, $connection) {
            $admission = app(FileSearchAdmission::class);
            $owner = $preparation->run->project->user;
            $claim = $admission->claim($owner, $preparation->run_id, $lease);
            expect($connection->table('file_search_operations')->where('id', $claim->intentId)->value('state'))->toBe('prepared');
            FileSearchOperation::created(function ($operation) use ($connection) {
                if ($operation->state->value === 'dispatched') {
                    expect(DB::transactionLevel())->toBe(1)
                        ->and($connection->table('file_search_operations')->where('state', 'dispatched')->count())->toBe(0);
                }
            });
            try {
                $admission->recordDispatchBarrier($owner, $claim, $lease, authorized: true);
            } finally {
                Event::forget('eloquent.created: '.FileSearchOperation::class);
            }
            expect(DB::transactionLevel())->toBe(0)
                ->and($connection->table('file_search_operations')->where('state', 'dispatched')->count())->toBe(1);
        });
    } finally {
        $connection->disconnect();
    }
});

test('sensitive local handles cannot enter jobs serialization logs or exception arguments', function () {
    $preparation = c3Preparation();
    $old = ini_set('zend.exception_ignore_args', '0');
    Log::spy();
    try {
        app(FileSearchProviderLock::class)->exclusive($preparation->getAttribute('provider_project_key'), function ($lease) use ($preparation) {
            $owner = $preparation->run->project->user;
            $admission = app(FileSearchAdmission::class);
            $claim = $admission->claim($owner, $preparation->run_id, $lease);
            $token = $preparation->fresh()->getAttribute('lease_token');
            expect(print_r($claim, true))->not->toContain($token)->and(print_r($lease, true))->not->toContain($token);
            c3Failure(fn () => serialize($claim), 'local_handle_not_serializable');
            c3Failure(fn () => serialize($lease), 'local_handle_not_serializable');
            c3Expire($preparation);
            try {
                $admission->recordDispatchBarrier($owner, $claim, $lease, authorized: true);
                $this->fail('Expired worker crossed barrier.');
            } catch (FileSearchCoordinationException $exception) {
                expect($exception->getMessage().$exception->getTraceAsString())->not->toContain($token, 'execution_policy_snapshot', 'Synthetic-sensitive-value');
            }
        });
        Log::shouldNotHaveReceived('error');
        Log::shouldNotHaveReceived('warning');
        Log::shouldNotHaveReceived('info');
    } finally {
        ini_set('zend.exception_ignore_args', $old);
    }
});

test('provider physical lock excludes independent windows worker until explicit release', function () {
    $preparation = c3Preparation();
    $second = c3Preparation();
    $marker = storage_path('framework/testing/c3-lock-'.bin2hex(random_bytes(8)));
    $worker = new Process([PHP_BINARY, base_path('tests/Support/file_search_admission_worker.php'), (string) $preparation->run_id, $marker], base_path(), [
        'APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => 'stateoftheart_testing',
        'GEMINI_API_KEY' => '', 'GEMINI_PROBE_ALLOW_REAL' => 'false',
    ], null, 30);
    $worker->start();
    try {
        $end = microtime(true) + 15;
        while (! is_file($marker.'.ready') && $worker->isRunning() && microtime(true) < $end) {
            usleep(10000);
        }
        expect(is_file($marker.'.ready'))->toBeTrue();
        c3Expire($preparation);
        foreach ([$preparation, $second] as $candidate) {
            c3Failure(fn () => app(FileSearchProviderLock::class)->exclusive($candidate->getAttribute('provider_project_key'), fn ($lease) => app(FileSearchAdmission::class)->claim($candidate->run->project->user, $candidate->run_id, $lease)), 'provider_busy');
        }
        file_put_contents($marker.'.release', 'release');
        $worker->wait();
        expect($worker->getExitCode())->toBe(0);
        app(FileSearchProviderLock::class)->exclusive($preparation->getAttribute('provider_project_key'), function ($lease) use ($preparation) {
            c3Failure(fn () => app(FileSearchAdmission::class)->claim($preparation->run->project->user, $preparation->run_id, $lease), 'permit_occupied');
        });
        expect(FileSearchOperation::count())->toBe(1);
    } finally {
        file_put_contents($marker.'.release', 'release');
        if ($worker->isRunning()) {
            $worker->stop();
        }
        @unlink($marker.'.ready');
        @unlink($marker.'.release');
    }
});
