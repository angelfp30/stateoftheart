<?php

use App\Actions\CreateAnalysisRun;
use App\Actions\RecoverFileSearchDispatches;
use App\Actions\RequestFileSearchPreparation;
use App\Jobs\AdvanceFileSearchPreparation;
use App\Models\FileSearchOperation;
use App\Models\FileSearchProviderControl;
use App\Models\RunFileSearch;
use App\Models\User;
use App\Services\Analysis\AnalysisConfiguration;
use App\Services\FileSearch\FileSearchCoordinationException;
use App\Services\FileSearch\FileSearchProviderLock;
use App\Services\FileSearch\FileSearchStoreCreation;
use App\Services\FileSearch\LocalPreparationWork;
use App\Support\TestingDatabaseGuard;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Support\AnalysisRunFixtures;
use Tests\Support\FileSearchOperationalFixtures;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(DatabaseMigrations::class);

beforeEach(function () {
    TestingDatabaseGuard::assertSafe(app());
    Storage::fake('documents', ['throw' => true]);
    Bus::fake();
    Http::preventStrayRequests();
    Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['name' => 'fileSearchStores/synthetic-c3'])]);
    config(['file_search.simulate_store_creation' => true, 'file_search.allow_real' => true, 'file_search.api_key' => 'synthetic-c3-key']);
});

function c3StorePreparation(string $key = 'projects/123456789012', array $overrides = []): RunFileSearch
{
    config(['file_search.provider_project_key' => $key, 'file_search.operational_policy' => array_replace(FileSearchOperationalFixtures::policy(), $overrides)]);
    $project = AnalysisRunFixtures::project();
    $configuration = AnalysisConfiguration::defaults(2);
    $configuration['indexing_enabled'] = true;
    $run = app(CreateAnalysisRun::class)->handle($project->user, $project, AnalysisRunFixtures::ids($project), (string) Str::uuid(), $configuration);

    return app(RequestFileSearchPreparation::class)->handle($project->user, $run);
}

function c3StoreDue(RunFileSearch $preparation): void
{
    DB::table('run_file_search')->where('run_id', $preparation->run_id)->update(['next_action_at' => DB::raw('requested_at')]);
}

function c3StoreExpire(RunFileSearch $preparation): void
{
    DB::table('run_file_search')->where('run_id', $preparation->run_id)->update(['lease_expires_at' => DB::raw("requested_at + interval '1 microsecond'")]);
}

function c3StoreRun(RunFileSearch $preparation): bool
{
    return app(FileSearchStoreCreation::class)->handle($preparation->run_id);
}

test('store confirmation commits after one HTTP with a visible dispatched barrier and no open transaction', function () {
    $preparation = c3StorePreparation();
    config(['database.connections.c3_observer' => config('database.connections.pgsql')]);
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake(function ($request) use ($preparation) {
        expect(DB::transactionLevel())->toBe(0)->and(DB::connection('c3_observer')->table('file_search_operations')->where('state', 'dispatched')->count())->toBe(1)
            ->and(DB::connection('c3_observer')->table('file_search_operations')->where('state', 'prepared')->count())->toBe(1)
            ->and($request->method())->toBe('POST')->and($request['displayName'])->toBe('soa-'.$preparation->correlation_key);

        return Http::response(['name' => 'fileSearchStores/synthetic-c3']);
    });
    try {
        expect(c3StoreRun($preparation))->toBeTrue();
        $preparation->refresh();
        expect($preparation->remote_store_name)->toBe('fileSearchStores/synthetic-c3')
            ->and($preparation->preparation_status->value)->toBe('preparing')->and($preparation->run->status->value)->toBe('queued')
            ->and($preparation->documents()->where('status', 'pending')->count())->toBe(5)
            ->and($preparation->getAttribute('lease_token'))->toBeNull()->and($preparation->getAttribute('next_action_at'))->toBeNull()
            ->and(FileSearchProviderControl::first()->getAttribute('busy_token'))->toBeNull()
            ->and(FileSearchOperation::orderBy('id')->pluck('state')->map->value->all())->toBe(['prepared', 'dispatched', 'confirmed']);
        expect(c3StoreRun($preparation))->toBeFalse();
        (new AdvanceFileSearchPreparation($preparation->run_id))->handle(app(LocalPreparationWork::class));
        Http::assertSentCount(1);
        expect(FileSearchOperation::count())->toBe(3)->and(app(RecoverFileSearchDispatches::class)->handle())->toBe(0);
    } finally {
        DB::purge('c3_observer');
    }
});

test('old C2 delivery is not activated without explicit bounded manual rearming', function () {
    $preparation = c3StorePreparation();
    config(['file_search.simulate_store_creation' => false, 'file_search.allow_real' => false]);
    (new AdvanceFileSearchPreparation($preparation->run_id))->handle(app(LocalPreparationWork::class));
    expect($preparation->fresh()->getAttribute('next_action_at'))->toBeNull();
    config(['file_search.simulate_store_creation' => true, 'file_search.allow_real' => true]);
    expect(c3StoreRun($preparation))->toBeFalse()->and(app(RecoverFileSearchDispatches::class)->handle())->toBe(0)
        ->and(app(RecoverFileSearchDispatches::class)->handle(1, rearmUnstarted: true))->toBe(1)
        ->and(app(RecoverFileSearchDispatches::class)->handle(1, rearmUnstarted: true))->toBe(0)
        ->and(RunFileSearch::count())->toBe(1)->and(FileSearchOperation::count())->toBe(0);
    expect(c3StoreRun($preparation))->toBeTrue();
    Http::assertSentCount(1);
});

test('pre-barrier rollback leaves a reusable prepared intent and never sends HTTP', function () {
    $preparation = c3StorePreparation();
    FileSearchOperation::created(function ($operation) {
        if ($operation->state->value === 'dispatched') {
            throw new RuntimeException('synthetic transaction failure');
        }
    });
    try {
        expect(c3StoreRun($preparation))->toBeFalse()->and(FileSearchOperation::count())->toBe(1);
        Http::assertNothingSent();
    } finally {
        Event::forget('eloquent.created: '.FileSearchOperation::class);
    }
    c3StoreExpire($preparation);
    expect(c3StoreRun($preparation))->toBeTrue()->and(FileSearchOperation::whereNull('intent_id')->count())->toBe(1);
    Http::assertSentCount(1);
});

test('unknown barrier commit result is quarantined without invoking HTTP', function () {
    $preparation = c3StorePreparation();
    FileSearchOperation::created(function ($operation) {
        if ($operation->state->value === 'dispatched') {
            DB::afterCommit(fn () => throw new RuntimeException('synthetic lost commit acknowledgement'));
        }
    });
    try {
        expect(c3StoreRun($preparation))->toBeFalse()
            ->and(FileSearchOperation::orderByDesc('id')->first()->state->value)->toBe('uncertain')
            ->and($preparation->fresh()->preparation_status->value)->toBe('needs_review')
            ->and(FileSearchProviderControl::first()->getAttribute('pause_code'))->toBe('store_uncertain');
        expect(c3StoreRun($preparation))->toBeFalse();
        Http::assertNothingSent();
    } finally {
        Event::forget('eloquent.created: '.FileSearchOperation::class);
    }
});

test('simulated failures never authorize an automatic second creation', function (string $scenario, string $state, ?string $pause) {
    $preparation = c3StorePreparation();
    $attempts = 0;
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake(function () use ($scenario, &$attempts) {
        $attempts++;

        return match ($scenario) {
            'timeout', 'response_lost' => throw new ConnectionException('synthetic sensitive upstream detail'),
            'empty' => Http::response([], 200),
            'malformed' => Http::response('{invalid', 200),
            'invalid_name' => Http::response(['name' => 'fileSearchStores/INVALID'], 200),
            'server' => Http::response([], 503),
            'quota' => Http::response(['error' => ['status' => 'RESOURCE_EXHAUSTED']], 429, ['Retry-After' => '90']),
            'resource_quota' => Http::response(['error' => ['status' => 'RESOURCE_EXHAUSTED']], 400),
            'authentication' => Http::response([], 403),
            default => Http::response([], 400),
        };
    });
    expect(c3StoreRun($preparation))->toBeFalse()->and($preparation->fresh()->remote_store_name)->toBeNull()
        ->and($preparation->fresh()->preparation_status->value)->toBe('needs_review')
        ->and(FileSearchOperation::orderByDesc('id')->first()->state->value)->toBe($state)
        ->and(FileSearchProviderControl::first()->getAttribute('pause_code'))->toBe($pause)
        ->and(FileSearchProviderControl::first()->getAttribute('busy_token'))->toBeNull()
        ->and(c3StoreRun($preparation))->toBeFalse()->and(app(RecoverFileSearchDispatches::class)->handle(25, true))->toBe(0)
        ->and(FileSearchOperation::whereNull('intent_id')->count())->toBe(1);
    expect($attempts)->toBe(1);
    if (in_array($scenario, ['timeout', 'response_lost'], true)) {
        Http::assertNothingSent(); // Laravel records responses, not failed fake callbacks.
    } else {
        Http::assertSentCount(1);
    }
    $operation = FileSearchOperation::orderByDesc('id')->first();
    expect($operation->getAttribute('reported_tokens'))->toBeNull()->and($operation->getAttribute('reserved_usd'))->toBeNull()
        ->and($operation->getAttribute('estimated_usd'))->toBeNull();
    if ($scenario === 'quota') {
        expect(FileSearchProviderControl::first()->getAttribute('paused_until'))->not->toBeNull();
    }
})->with([
    ['timeout', 'uncertain', 'store_uncertain'], ['response_lost', 'uncertain', 'store_uncertain'],
    ['empty', 'uncertain', 'store_uncertain'], ['malformed', 'uncertain', 'store_uncertain'], ['invalid_name', 'uncertain', 'store_uncertain'],
    ['server', 'uncertain', 'store_uncertain'], ['quota', 'rejected', 'provider_quota'], ['resource_quota', 'rejected', 'provider_quota'],
    ['authentication', 'rejected', 'provider_authentication'], ['bad_request', 'rejected', null],
]);

test('a received identity is encrypted as unconfirmed evidence when confirmation persistence fails', function () {
    $preparation = c3StorePreparation();
    FileSearchOperation::created(function ($operation) {
        if ($operation->state->value === 'confirmed') {
            throw new RuntimeException('synthetic persistence failure');
        }
    });
    try {
        expect(c3StoreRun($preparation))->toBeFalse()->and($preparation->fresh()->remote_store_name)->toBeNull();
        $event = FileSearchOperation::orderByDesc('id')->first();
        expect($event->state->value)->toBe('uncertain')->and($event->getAttribute('received_store_evidence'))->toBe('fileSearchStores/synthetic-c3')
            ->and($event->getRawOriginal('received_store_evidence'))->not->toContain('fileSearchStores/')
            ->and($event->getAttribute('remote_store_name'))->toBeNull()->and($event->toJson())->not->toContain('synthetic-c3', 'received_store_evidence');
        c3StoreExpire($preparation);
        expect(app(RecoverFileSearchDispatches::class)->handle())->toBe(0)
            ->and($preparation->fresh()->getAttribute('lease_token'))->toBeNull()
            ->and(FileSearchProviderControl::first()->getAttribute('pause_code'))->toBe('store_uncertain');
        Http::assertSentCount(1);
    } finally {
        Event::forget('eloquent.created: '.FileSearchOperation::class);
    }
});

test('an unknown successful local commit is reread without another HTTP or uncertain observation', function () {
    $preparation = c3StorePreparation();
    FileSearchOperation::created(function ($operation) {
        if ($operation->state->value === 'confirmed') {
            DB::afterCommit(fn () => throw new RuntimeException('synthetic commit acknowledgement lost'));
        }
    });
    try {
        expect(c3StoreRun($preparation))->toBeTrue()->and($preparation->fresh()->remote_store_name)->toBe('fileSearchStores/synthetic-c3')
            ->and(FileSearchOperation::where('state', 'uncertain')->count())->toBe(0)->and(FileSearchOperation::count())->toBe(3);
        Http::assertSentCount(1);
    } finally {
        Event::forget('eloquent.created: '.FileSearchOperation::class);
    }
});

test('an expired lease during HTTP preserves evidence without a stale confirmation', function () {
    $preparation = c3StorePreparation();
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake(function () use ($preparation) {
        c3StoreExpire($preparation);
        expect(fn () => app(FileSearchProviderLock::class)->acquire($preparation->getAttribute('provider_project_key')))->toThrow(FileSearchCoordinationException::class);

        return Http::response(['name' => 'fileSearchStores/synthetic-late']);
    });
    expect(c3StoreRun($preparation))->toBeFalse()->and($preparation->fresh()->remote_store_name)->toBeNull()
        ->and(FileSearchOperation::orderByDesc('id')->first()->getAttribute('received_store_evidence'))->toBe('fileSearchStores/synthetic-late')
        ->and(FileSearchOperation::where('state', 'confirmed')->count())->toBe(0)
        ->and(c3StoreRun($preparation))->toBeFalse();
    Http::assertSentCount(1);
});

test('a replaced token rejects stale result evidence and preserves the dispatched prohibition', function () {
    $preparation = c3StorePreparation();
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake(function () use ($preparation) {
        // Synthetic revocation respects the restrictive FK: release child first.
        DB::table('file_search_provider_controls')->update(['busy_run_id' => null, 'busy_intent_id' => null, 'busy_token' => null, 'busy_since' => null]);
        DB::table('run_file_search')->where('run_id', $preparation->run_id)->update(['lease_token' => null, 'lease_expires_at' => null]);

        return Http::response(['name' => 'fileSearchStores/synthetic-late']);
    });
    expect(c3StoreRun($preparation))->toBeFalse()->and($preparation->fresh()->remote_store_name)->toBeNull()
        ->and(FileSearchOperation::count())->toBe(2);
    expect(c3StoreRun($preparation))->toBeFalse()->and(FileSearchOperation::orderByDesc('id')->first()->state->value)->toBe('uncertain');
    Http::assertSentCount(1);
});

test('failure of confirmation and evidence storage retains durable dispatched and permits no resend', function () {
    $preparation = c3StorePreparation();
    FileSearchOperation::created(function ($operation) {
        if (in_array($operation->state->value, ['confirmed', 'uncertain'], true)) {
            throw new RuntimeException('synthetic SQL unavailable');
        }
    });
    try {
        expect(c3StoreRun($preparation))->toBeFalse()->and(FileSearchOperation::count())->toBe(2)
            ->and($preparation->fresh()->getAttribute('lease_token'))->not->toBeNull();
    } finally {
        Event::forget('eloquent.created: '.FileSearchOperation::class);
    }
    c3StoreExpire($preparation);
    expect(c3StoreRun($preparation))->toBeFalse()->and(FileSearchOperation::orderByDesc('id')->first()->state->value)->toBe('uncertain');
    Http::assertSentCount(1);
});

test('an error releasing the technical permit rolls back confirmation and retains uncertain evidence', function () {
    $preparation = c3StorePreparation();
    FileSearchProviderControl::updating(function ($control) {
        if ($control->getOriginal('busy_token') !== null && $control->getAttribute('busy_token') === null) {
            throw new RuntimeException('synthetic release failure');
        }
    });
    try {
        expect(c3StoreRun($preparation))->toBeFalse()->and($preparation->fresh()->remote_store_name)->toBeNull()
            ->and(FileSearchOperation::orderByDesc('id')->first()->getAttribute('received_store_evidence'))->toBe('fileSearchStores/synthetic-c3')
            ->and(FileSearchProviderControl::first()->getAttribute('pause_code'))->toBe('store_uncertain');
        Http::assertSentCount(1);
    } finally {
        Event::forget('eloquent.updating: '.FileSearchProviderControl::class);
    }
});

test('lost recovery dispatch remains durably throttled and can be scheduled again without duplicate roots', function () {
    $first = c3StorePreparation();
    $second = c3StorePreparation();
    c3StoreDue($first);
    c3StoreDue($second);
    expect(app(RecoverFileSearchDispatches::class)->handle(1))->toBe(1);
    $firstAction = $first->fresh()->getAttribute('next_action_at');
    expect($firstAction->isFuture())->toBeTrue()->and(FileSearchOperation::count())->toBe(0)
        ->and(app(RecoverFileSearchDispatches::class)->handle(1))->toBe(1)
        ->and(app(RecoverFileSearchDispatches::class)->handle(1))->toBe(0);
    c3StoreDue($first);
    expect(app(RecoverFileSearchDispatches::class)->handle(1))->toBe(1)->and(RunFileSearch::count())->toBe(2);
    Http::assertNothingSent();
});

test('provider uncertainty blocks another run while another provider remains independent', function () {
    $first = c3StorePreparation();
    $second = c3StorePreparation();
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake(fn () => throw new ConnectionException('synthetic lost result'));
    expect(c3StoreRun($first))->toBeFalse()->and(fn () => c3StoreRun($second))->toThrow(FileSearchCoordinationException::class);
    $other = c3StorePreparation('projects/987654321098');
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response(['name' => 'fileSearchStores/synthetic-other'])]);
    expect(c3StoreRun($other))->toBeTrue()->and(FileSearchOperation::whereNull('intent_id')->count())->toBe(2);
    Http::assertSentCount(1);
});

test('independent Windows process excludes the same run and provider throughout simulated HTTP', function (bool $expire) {
    $preparation = c3StorePreparation();
    $second = c3StorePreparation();
    $marker = storage_path('framework/testing/c3-store-'.bin2hex(random_bytes(8)));
    $worker = new Process([PHP_BINARY, base_path('tests/Support/file_search_store_worker.php'), (string) $preparation->run_id,
        Storage::disk('documents')->path(''), $marker, $expire ? 'late' : 'normal'], base_path(), [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => 'stateoftheart_testing',
            'GEMINI_API_KEY' => '', 'GEMINI_PROBE_ALLOW_REAL' => 'false',
        ], null, 40);
    $worker->start();
    try {
        $end = microtime(true) + 15;
        while (! is_file($marker.'.ready') && $worker->isRunning() && microtime(true) < $end) {
            usleep(10000);
        }
        expect(is_file($marker.'.ready'))->toBeTrue();
        if ($expire) {
            c3StoreExpire($preparation);
        }
        foreach ([$preparation, $second] as $candidate) {
            expect(fn () => c3StoreRun($candidate))->toThrow(FileSearchCoordinationException::class);
        }
        Http::assertNothingSent();
        $other = c3StorePreparation('projects/987654321098');
        expect(c3StoreRun($other))->toBeTrue();
        file_put_contents($marker.'.release', 'release');
        $worker->wait();
        expect($worker->getExitCode())->toBe(0)->and($worker->getOutput())->toBe('synthetic-worker-safe')
            ->and($preparation->fresh()->remote_store_name)->toBe($expire ? null : 'fileSearchStores/synthetic-child')
            ->and(FileSearchOperation::where('run_id', $preparation->run_id)->whereNull('intent_id')->count())->toBe(1);
        if ($expire) {
            expect(FileSearchOperation::where('run_id', $preparation->run_id)->orderByDesc('id')->first()->getAttribute('received_store_evidence'))->toBe('fileSearchStores/synthetic-child');
        }
        Http::assertSentCount(1);
    } finally {
        file_put_contents($marker.'.release', 'release');
        if ($worker->isRunning()) {
            $worker->stop();
        }
        @unlink($marker.'.ready');
        @unlink($marker.'.release');
    }
})->with([false, true]);

test('child process cannot inherit an HTTP fake or use an unstubbed transport', function () {
    $preparation = c3StorePreparation();
    $worker = new Process([PHP_BINARY, base_path('tests/Support/file_search_store_worker.php'), (string) $preparation->run_id,
        Storage::disk('documents')->path(''), 'unused-synthetic-marker', 'no_fake'], base_path(), [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => 'stateoftheart_testing',
            'GEMINI_API_KEY' => '', 'GEMINI_PROBE_ALLOW_REAL' => 'false',
        ], null, 30);
    $worker->run();
    expect($worker->getExitCode())->toBe(0)->and($worker->getOutput())->toBe('synthetic-worker-safe')
        ->and($preparation->fresh()->remote_store_name)->toBeNull()
        ->and(FileSearchOperation::orderByDesc('id')->first()->state->value)->toBe('uncertain');
    Http::assertNothingSent();
});

test('a store belonging to another run cannot be rebound by a successful-looking response', function () {
    $first = c3StorePreparation();
    expect(c3StoreRun($first))->toBeTrue();
    $second = c3StorePreparation('projects/987654321098');
    expect(c3StoreRun($second))->toBeFalse()->and($second->fresh()->remote_store_name)->toBeNull()
        ->and($first->fresh()->remote_store_name)->toBe('fileSearchStores/synthetic-c3')
        ->and(FileSearchOperation::orderByDesc('id')->first()->getAttribute('received_store_evidence'))->toBe('fileSearchStores/synthetic-c3');
    Http::assertSentCount(2);
});

test('private response evidence never appears in jobs logs or safe exception traces', function () {
    $preparation = c3StorePreparation();
    $old = ini_set('zend.exception_ignore_args', '0');
    Log::spy();
    FileSearchOperation::created(function ($operation) {
        if ($operation->state->value === 'confirmed') {
            throw new RuntimeException('synthetic-c3-key fileSearchStores/synthetic-c3');
        }
    });
    try {
        expect(c3StoreRun($preparation))->toBeFalse();
        $token = $preparation->fresh()->getAttribute('lease_token');
        $job = serialize(new AdvanceFileSearchPreparation($preparation->run_id));
        expect($job)->not->toContain($token, 'synthetic-c3-key', 'fileSearchStores/', 'received_store_evidence', 'private_path');
        $event = FileSearchOperation::orderByDesc('id')->first();
        DB::table('file_search_operations')->where('id', $event->id)->update(['received_store_evidence' => 'invalid-encrypted-evidence']);
        try {
            $event->fresh()->getAttribute('received_store_evidence');
            $this->fail('Tampered evidence was accepted.');
        } catch (LogicException $exception) {
            expect($exception->getMessage().$exception->getTraceAsString())->not->toContain($token, 'synthetic-c3-key', 'fileSearchStores/synthetic-c3')
                ->and($exception->getPrevious())->toBeNull();
        }
        Log::shouldNotHaveReceived('error');
        Log::shouldNotHaveReceived('warning');
        Log::shouldNotHaveReceived('info');
    } finally {
        Event::forget('eloquent.created: '.FileSearchOperation::class);
        ini_set('zend.exception_ignore_args', $old);
    }
});

test('manual rearming revalidates private originals and skips changed policy and disabled configuration', function (string $condition) {
    $preparation = c3StorePreparation();
    DB::table('run_file_search')->where('run_id', $preparation->run_id)->update(['next_action_at' => null]);
    match ($condition) {
        'original' => Storage::disk('documents')->delete($preparation->run->runDocuments->first()->document->private_path),
        'policy' => config(['file_search.operational_policy.max_requests_per_window' => 999]),
        'disabled' => config(['file_search.allow_real' => false]),
    };
    if ($condition === 'disabled') {
        expect(fn () => app(RecoverFileSearchDispatches::class)->handle(1, true))->toThrow(FileSearchCoordinationException::class);
    } else {
        expect(app(RecoverFileSearchDispatches::class)->handle(1, true))->toBe(0);
    }
    expect($preparation->fresh()->getAttribute('next_action_at'))->toBeNull()->and(FileSearchOperation::count())->toBe(0);
    Http::assertNothingSent();
})->with(['original', 'policy', 'disabled']);

test('shared quota pause expires only for other eligible work and never rearms the rejected creation', function () {
    $first = c3StorePreparation();
    $second = c3StorePreparation();
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response(['error' => ['status' => 'RESOURCE_EXHAUSTED']], 429, ['Retry-After' => '90'])]);
    expect(c3StoreRun($first))->toBeFalse()->and(fn () => c3StoreRun($second))->toThrow(FileSearchCoordinationException::class);
    DB::table('file_search_provider_controls')->update(['paused_until' => DB::raw('created_at'), 'next_request_at' => DB::raw('created_at')]);
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response(['name' => 'fileSearchStores/synthetic-after-quota'])]);
    expect(c3StoreRun($second))->toBeTrue()->and(c3StoreRun($first))->toBeFalse()
        ->and(FileSearchProviderControl::first()->getAttribute('pause_code'))->toBeNull()
        ->and(FileSearchOperation::where('run_id', $first->run_id)->whereNull('intent_id')->count())->toBe(1);
    Http::assertSentCount(1);
});

test('provider pacing does not become a five second production default', function () {
    $first = c3StorePreparation();
    $second = c3StorePreparation();
    expect(c3StoreRun($first))->toBeTrue()->and(fn () => c3StoreRun($second))->toThrow(FileSearchCoordinationException::class)
        ->and(FileSearchOperation::where('run_id', $second->run_id)->count())->toBe(0);
    Http::assertSentCount(1);
});

test('cleanup reserve remains unavailable for additional store creation', function () {
    $policy = ['max_requests_per_window' => 2, 'max_requests_per_preparation' => 1, 'cleanup_request_reserve' => 1,
        'max_polls_per_document' => 1, 'max_pages_per_verification' => 1];
    $first = c3StorePreparation(overrides: $policy);
    $second = c3StorePreparation(overrides: $policy);
    expect(c3StoreRun($first))->toBeTrue();
    DB::table('file_search_provider_controls')->update(['next_request_at' => DB::raw('created_at')]);
    expect(fn () => c3StoreRun($second))->toThrow(FileSearchCoordinationException::class)
        ->and(FileSearchOperation::where('run_id', $second->run_id)->count())->toBe(0);
    Http::assertSentCount(1);
});

test('owner binding and immutable input are checked again before claiming or sending', function (string $condition) {
    $preparation = c3StorePreparation();
    if ($condition === 'owner') {
        DB::table('run_file_search')->where('run_id', $preparation->run_id)->update(['requested_by_user_id' => User::factory()->create()->id]);
    } else {
        $selected = $preparation->run->runDocuments->first();
        DB::table('run_documents')->where('id', $selected->id)->update(['original_name_snapshot' => 'synthetic-altered.pdf']);
    }
    expect(fn () => c3StoreRun($preparation))->toThrow(FileSearchCoordinationException::class)
        ->and(FileSearchOperation::count())->toBe(0)->and($preparation->fresh()->getAttribute('lease_token'))->toBeNull();
    Http::assertNothingSent();
})->with(['owner', 'selection']);

test('lost queue delivery after durable recovery scheduling survives a dispatcher exception', function () {
    $preparation = c3StorePreparation();
    c3StoreDue($preparation);
    $dispatcher = Bus::getFacadeRoot();
    Bus::shouldReceive('dispatch')->once()->andThrow(new RuntimeException('synthetic queue unavailable'));
    expect(app(RecoverFileSearchDispatches::class)->handle(1))->toBe(0)
        ->and($preparation->fresh()->getAttribute('next_action_at')->isFuture())->toBeTrue()
        ->and(app(RecoverFileSearchDispatches::class)->handle(1))->toBe(0)
        ->and(FileSearchOperation::count())->toBe(0);
    Bus::swap($dispatcher);
    Bus::fake();
    c3StoreDue($preparation);
    expect(app(RecoverFileSearchDispatches::class)->handle(1))->toBe(1);
    Bus::assertDispatchedTimes(AdvanceFileSearchPreparation::class, 1);
    Http::assertNothingSent();
});

test('synchronous recovery dispatch runs after commit and after releasing the physical lock', function () {
    $preparation = c3StorePreparation();
    c3StoreDue($preparation);
    Bus::shouldReceive('dispatch')->once()->andReturnUsing(function ($job) {
        expect(DB::transactionLevel())->toBe(0)->and($job->afterCommit)->toBeTrue();
        $job->handle(app(LocalPreparationWork::class));
    });
    expect(app(RecoverFileSearchDispatches::class)->handle(1))->toBe(1)
        ->and($preparation->fresh()->remote_store_name)->toBe('fileSearchStores/synthetic-c3');
    Http::assertSentCount(1);
});

test('lease revocation during confirmation rolls back the remote binding before quarantining', function () {
    $preparation = c3StorePreparation();
    FileSearchOperation::created(function ($operation) use ($preparation) {
        if ($operation->state->value === 'confirmed') {
            c3StoreExpire($preparation);
        }
    });
    try {
        expect(c3StoreRun($preparation))->toBeFalse()->and($preparation->fresh()->remote_store_name)->toBeNull()
            ->and(FileSearchOperation::where('state', 'confirmed')->count())->toBe(0)
            ->and(FileSearchOperation::orderByDesc('id')->first()->getAttribute('received_store_evidence'))->toBe('fileSearchStores/synthetic-c3');
        Http::assertSentCount(1);
    } finally {
        Event::forget('eloquent.created: '.FileSearchOperation::class);
    }
});

test('the database restricts encrypted evidence to uncertain creation observations', function () {
    $preparation = c3StorePreparation();
    expect(c3StoreRun($preparation))->toBeTrue();
    $event = FileSearchOperation::where('state', 'confirmed')->first();
    expect(fn () => DB::transaction(fn () => DB::table('file_search_operations')->where('id', $event->id)->update([
        'received_store_evidence' => Crypt::encryptString('fileSearchStores/synthetic-c3'),
    ])))->toThrow(QueryException::class);
    expect($event->fresh()->getAttribute('received_store_evidence'))->toBeNull();
    Http::assertSentCount(1);
});
