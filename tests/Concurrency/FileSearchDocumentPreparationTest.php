<?php

use App\Actions\CreateAnalysisRun;
use App\Actions\RecoverFileSearchDispatches;
use App\Actions\RequestFileSearchPreparation;
use App\Jobs\AdvanceFileSearchPreparation;
use App\Models\FileSearchOperation;
use App\Models\RunFileSearch;
use App\Services\Analysis\AnalysisConfiguration;
use App\Services\FileSearch\FileSearchAdmission;
use App\Services\FileSearch\FileSearchCoordinationException;
use App\Services\FileSearch\FileSearchDocumentClock;
use App\Services\FileSearch\FileSearchProviderLock;
use App\Services\FileSearch\FileSearchStoreCreation;
use App\Services\FileSearch\LocalPreparationWork;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\AnalysisRunFixtures;
use Tests\Support\FileSearchOperationalFixtures;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(DatabaseMigrations::class);

class C4Clock extends FileSearchDocumentClock
{
    public float $elapsed = 0;

    public ?float $jump = null;

    public function __construct(public CarbonImmutable $base) {}

    public function now(): CarbonImmutable
    {
        $this->elapsed += 0.000001;
        $now = $this->base->addMicroseconds((int) round($this->elapsed * 1_000_000));
        Date::setTestNow($now);

        return $now;
    }

    public function seconds(): float
    {
        $value = $this->elapsed;
        if ($this->jump !== null) {
            $this->elapsed += $this->jump;
            $this->jump = null;
        }

        return $value;
    }

    public function wait(float $seconds): void
    {
        $this->elapsed += $seconds;
    }
}

beforeEach(function () {
    Storage::fake('documents', ['throw' => true]);
    Bus::fake();
    Http::swap(new Factory);
    Http::preventStrayRequests();
    config([
        'file_search.simulate_store_creation' => true, 'file_search.simulate_document_preparation' => true,
        'file_search.allow_real' => true, 'file_search.api_key' => 'synthetic-c4-secret',
        'file_search.provider_project_key' => 'projects/123456789012',
        'file_search.operational_policy' => array_replace(FileSearchOperationalFixtures::policy(), [
            'min_request_interval_seconds' => 1, 'max_requests_per_window' => 100,
            'request_window_seconds' => 1800, 'max_requests_per_preparation' => 80,
            'max_polls_per_document' => 12, 'document_window_seconds' => 300, 'preparation_window_seconds' => 1800,
        ]),
    ]);
});

afterEach(function () {
    Date::setTestNow(null);
    Carbon::setTestNow(null);
});

function c4Preparation(bool $compatible = true, bool $interruptedHandoff = false): RunFileSearch
{
    $project = AnalysisRunFixtures::project();
    $configuration = $compatible ? AnalysisConfiguration::documentSimulation() : AnalysisConfiguration::defaults(2);
    $configuration['indexing_enabled'] = true;
    // Reverse the ID order to prove that processing follows the frozen positions.
    $run = app(CreateAnalysisRun::class)->handle($project->user, $project, array_reverse(AnalysisRunFixtures::ids($project)), (string) Str::uuid(), $configuration);
    $preparation = app(RequestFileSearchPreparation::class)->handle($project->user, $run);
    $clock = new C4Clock(CarbonImmutable::parse(DB::selectOne('select clock_timestamp() as instant')->instant));
    app()->instance(FileSearchDocumentClock::class, $clock);
    DB::table('run_file_search')->where('run_id', $run->id)->update(['next_action_at' => DB::raw('requested_at')]);
    Http::fake(['*' => Http::response(['name' => 'fileSearchStores/synthetic-c4'])]);
    if ($interruptedHandoff) {
        // Persist the real C3 confirmation, then simulate losing the worker before
        // AdvanceFileSearchPreparation can schedule the first document.
        expect(app(FileSearchStoreCreation::class)->handle($run->id))->toBeTrue();
    } else {
        c4Job($preparation);
    }
    expect($preparation->fresh()->remote_store_name)->not->toBeNull();
    if ($compatible && ! $interruptedHandoff) {
        expect($preparation->fresh()->getAttribute('next_action_at'))->not->toBeNull();
    }
    if (! $compatible && ! $interruptedHandoff) {
        DB::table('run_file_search')->where('run_id', $run->id)->update(['next_action_at' => $clock->now()->format('Y-m-d H:i:s.uP')]);
    }
    Http::swap(new Factory);
    Http::preventStrayRequests();

    return $preparation->fresh();
}

function c4Job(RunFileSearch $preparation): void
{
    (new AdvanceFileSearchPreparation($preparation->run_id))->handle(app(LocalPreparationWork::class));
}

function c4Due(RunFileSearch $preparation): void
{
    $clock = app(FileSearchDocumentClock::class);
    $next = $preparation->fresh()->getAttribute('next_action_at');
    if ($next !== null) {
        $clock->elapsed += max(0, $clock->now()->diffInSeconds($next, false));
    }
}

function c4Fake(?Closure $override = null): void
{
    app()->instance('c4.calls', new ArrayObject);
    Http::fake(function ($request, $options) use ($override) {
        expect(DB::transactionLevel())->toBe(0)->and($options['timeout'])->toBe(15)->and($options['connect_timeout'])->toBe(5);
        $kind = $request->hasHeader('X-Goog-Upload-Protocol') ? 'start_upload'
            : ($request->method() === 'POST' ? 'finish_upload' : (str_contains($request->url(), '/operations/') ? 'get_operation' : 'get_document'));
        $intent = FileSearchOperation::whereNull('intent_id')->where('kind', $kind)->latest('id')->firstOrFail();
        expect($intent->observations()->latest('id')->first()->state->value)->toBe('dispatched');
        $id = $intent->run_document_id;
        app('c4.calls')->append([$kind, $id]);
        if ($override !== null && ($response = $override($kind, $request, $id)) !== null) {
            return $response;
        }
        $store = 'fileSearchStores/synthetic-c4';

        return match ($kind) {
            'start_upload' => Http::response('', 200, ['X-Goog-Upload-URL' => 'https://generativelanguage.googleapis.com/upload/v1beta/'.$store.':uploadToFileSearchStore?upload_id=doc-'.$id]),
            'finish_upload' => Http::response(['name' => $store.'/upload/operations/op-'.$id], 200, ['X-Goog-Upload-Status' => 'final']),
            'get_operation' => Http::response(['name' => $store.'/upload/operations/op-'.$id, 'done' => true, 'response' => ['documentName' => $store.'/documents/doc-'.$id]]),
            'get_document' => Http::response(['name' => $store.'/documents/doc-'.$id, 'state' => 'STATE_ACTIVE']),
        };
    });
}

test('five PDFs advance sequentially in frozen order with durable independent barriers and no ready', function () {
    $preparation = c4Preparation();
    $positions = $preparation->run->runDocuments()->pluck('id')->all();
    $uploads = [];
    c4Fake(function ($kind, $request, $id) use (&$uploads, $preparation) {
        if ($kind === 'start_upload') {
            $uploads[] = $id;
            expect(fn () => app(FileSearchProviderLock::class)->acquire($preparation->getAttribute('provider_project_key')))->toThrow(FileSearchCoordinationException::class);
        }

        return null;
    });
    for ($i = 0; $i < 15; $i++) {
        c4Due($preparation);
        $before = Http::recorded()->count();
        c4Job($preparation);
        expect(Http::recorded()->count() - $before)->toBe($i % 3 === 0 ? 2 : 1);
        // Duplicate delivery neither advances queries early nor repeats uploads.
        c4Job($preparation);
        expect(Http::recorded()->count() - $before)->toBe($i % 3 === 0 ? 2 : 1);
    }
    expect($uploads)->toBe($positions)->and($preparation->fresh()->preparation_status->value)->toBe('indexing')
        ->and($preparation->fresh()->getAttribute('ready_at'))->toBeNull()->and($preparation->run->fresh()->status->value)->toBe('queued')
        ->and($preparation->run->fresh()->started_at)->toBeNull()->and($preparation->fresh()->getAttribute('next_action_at'))->toBeNull()
        ->and($preparation->documents()->where('status', 'active')->count())->toBe(5);
    foreach ($preparation->documents as $document) {
        expect($document->provider_state)->toBe('STATE_ACTIVE')->and($document->remote_document_name)->toBe('fileSearchStores/synthetic-c4/documents/doc-'.$document->run_document_id)
            ->and($document->operations()->where('kind', 'finish_upload')->where('state', 'confirmed')->exists())->toBeTrue();
    }
    Http::assertSentCount(20);
});

test('incompatible historical profile is stopped without rewriting its snapshot or sending HTTP', function () {
    $preparation = c4Preparation(false);
    $snapshot = $preparation->run->configuration_snapshot;
    c4Fake();
    c4Job($preparation);
    expect($preparation->fresh()->preparation_status->value)->toBe('needs_review')->and($preparation->run->fresh()->configuration_snapshot)->toBe($snapshot);
    Http::assertNothingSent();
});

test('job budget or effective preparation lease below 45 seconds prevents starting', function (bool $lease) {
    $preparation = c4Preparation();
    c4Due($preparation);
    if ($lease) {
        app(FileSearchDocumentClock::class)->elapsed += 1750;
    } else {
        app(FileSearchDocumentClock::class)->jump = 11;
    }
    c4Fake();
    c4Job($preparation);
    expect($preparation->fresh()->preparation_status->value)->toBe('needs_review');
    Http::assertNothingSent();
})->with([true, false]);

test('two 15 second requests fit the 55 second logical deadline including the in-memory session', function () {
    $preparation = c4Preparation();
    c4Fake(function ($kind) {
        if (in_array($kind, ['start_upload', 'finish_upload'])) {
            app(FileSearchDocumentClock::class)->elapsed += 15;
        }

        return null;
    });
    c4Due($preparation);
    $initial = app(FileSearchDocumentClock::class)->elapsed;
    app(FileSearchDocumentClock::class)->jump = 9;
    FileSearchOperation::created(function ($operation) {
        if ($operation->kind->value === 'start_upload' && $operation->state->value === 'confirmed') {
            app(FileSearchDocumentClock::class)->elapsed += 5;
        }
        if ($operation->kind->value === 'finish_upload' && $operation->state->value === 'dispatched') {
            app(FileSearchDocumentClock::class)->elapsed += 1;
        }
        if ($operation->kind->value === 'finish_upload' && $operation->state->value === 'awaiting_remote') {
            app(FileSearchDocumentClock::class)->elapsed += 5;
        }
    });
    try {
        c4Job($preparation);
    } finally {
        Event::forget('eloquent.created: '.FileSearchOperation::class);
    }
    expect(app(FileSearchDocumentClock::class)->elapsed - $initial)->toBeGreaterThanOrEqual(50)->toBeLessThan(55);
    expect($preparation->documents()->where('status', 'indexing')->count())->toBe(1)->and($preparation->fresh()->preparation_status->value)->toBe('indexing');
    Http::assertSentCount(2);
});

test('less than 20 seconds after start preserves session-loss evidence and never finalizes or starts again', function () {
    $preparation = c4Preparation();
    c4Fake(function ($kind) {
        if ($kind === 'start_upload') {
            app(FileSearchDocumentClock::class)->elapsed += 36;
        }

        return null;
    });
    c4Due($preparation);
    c4Job($preparation);
    c4Job($preparation);
    expect($preparation->fresh()->preparation_status->value)->toBe('needs_review')
        ->and(FileSearchOperation::where('kind', 'start_upload')->where('state', 'confirmed')->count())->toBe(1)
        ->and(FileSearchOperation::where('kind', 'finish_upload')->where('state', 'dispatched')->count())->toBe(0);
    Http::assertSentCount(1);
});

test('uncertain upload mutations never repeat and preserve known received operation evidence', function (string $scenario) {
    $preparation = c4Preparation();
    if ($scenario === 'persistence') {
        FileSearchOperation::creating(function ($operation) {
            if ($operation->kind->value === 'finish_upload' && $operation->state->value === 'awaiting_remote') {
                throw new RuntimeException('synthetic result persistence loss');
            }
        });
    }
    c4Fake(function ($kind) use ($scenario) {
        if (($scenario === 'start' && $kind === 'start_upload') || ($scenario === 'finish' && $kind === 'finish_upload')) {
            throw new ConnectionException('synthetic sensitive transport loss');
        }

        return null;
    });
    try {
        c4Due($preparation);
        c4Job($preparation);
        c4Job($preparation);
        expect($preparation->fresh()->preparation_status->value)->toBe('needs_review')
            ->and(FileSearchOperation::where('state', 'uncertain')->count())->toBe(1)
            ->and($preparation->fresh()->providerControl->getAttribute('pause_code'))->not->toBeNull();
        if ($scenario === 'persistence') {
            expect(FileSearchOperation::where('state', 'uncertain')->first()->remote_resource_name)->toContain('/upload/operations/');
        }
        expect(app('c4.calls')->count())->toBe($scenario === 'start' ? 1 : 2);
    } finally {
        Event::forget('eloquent.creating: '.FileSearchOperation::class);
    }
})->with(['start', 'finish', 'persistence']);

test('known operation survives restart and pending or absent document is followed without reupload', function (bool $absent) {
    $preparation = c4Preparation();
    $reads = 0;
    c4Fake(function ($kind, $request, $id) use (&$reads, $absent) {
        if ($kind === 'get_document' && ++$reads === 1) {
            return $absent ? Http::response(['error' => ['status' => 'NOT_FOUND']], 404)
                : Http::response(['name' => 'fileSearchStores/synthetic-c4/documents/doc-'.$id, 'state' => 'STATE_PENDING']);
        }

        return null;
    });
    for ($i = 0; $i < 4; $i++) {
        c4Due($preparation);
        app()->forgetInstance(FileSearchAdmission::class);
        c4Job($preparation);
    }
    expect($preparation->documents()->where('status', 'active')->count())->toBe(1)
        ->and(FileSearchOperation::whereNull('intent_id')->where('kind', 'start_upload')->count())->toBe(1)
        ->and(FileSearchOperation::whereNull('intent_id')->whereIn('kind', ['get_operation', 'get_document'])->count())->toBe(3);
    Http::assertSentCount(5);
})->with([true, false]);

test('a lost GET consumes a durable attempt and waits before retrying the same identity', function () {
    $preparation = c4Preparation();
    $lost = false;
    c4Fake(function ($kind) use (&$lost) {
        if ($kind === 'get_operation' && ! $lost) {
            $lost = true;
            throw new ConnectionException('lost GET');
        }

        return null;
    });
    c4Due($preparation);
    c4Job($preparation);
    c4Due($preparation);
    c4Job($preparation);
    c4Job($preparation);
    expect(FileSearchOperation::where('kind', 'get_operation')->where('state', 'dispatched')->count())->toBe(1)
        ->and($preparation->fresh()->preparation_status->value)->toBe('indexing');
    c4Due($preparation);
    c4Job($preparation);
    expect(FileSearchOperation::where('kind', 'get_operation')->where('state', 'dispatched')->count())->toBe(2);
    expect(app('c4.calls')->count())->toBe(4);
});

test('twelve combined reads or the persisted document deadline stop polling across restarts', function (bool $deadline) {
    $preparation = c4Preparation();
    c4Fake(function ($kind, $request, $id) {
        if ($kind === 'get_operation') {
            return Http::response(['name' => 'fileSearchStores/synthetic-c4/upload/operations/op-'.$id]);
        }

        return null;
    });
    c4Due($preparation);
    c4Job($preparation);
    if ($deadline) {
        app(FileSearchDocumentClock::class)->elapsed += 301;
    } else {
        for ($i = 0; $i < 12; $i++) {
            c4Due($preparation);
            c4Job($preparation);
        }
    }
    c4Due($preparation);
    c4Job($preparation);
    expect($preparation->fresh()->preparation_status->value)->toBe('needs_review')
        ->and(FileSearchOperation::where('kind', 'get_operation')->where('state', 'dispatched')->count())->toBe($deadline ? 0 : 12);
    Http::assertSentCount($deadline ? 2 : 14);
})->with([true, false]);

test('manual recovery dispatches due document work after commit and physical unlock without resetting its next date', function () {
    $preparation = c4Preparation();
    c4Fake();
    c4Due($preparation);
    c4Job($preparation);
    $next = $preparation->fresh()->getAttribute('next_action_at');
    expect(app(RecoverFileSearchDispatches::class)->handle())->toBe(0)->and($preparation->fresh()->getAttribute('next_action_at')->equalTo($next))->toBeTrue();
    c4Due($preparation);
    expect(app(RecoverFileSearchDispatches::class)->handle())->toBe(1)->and(app(RecoverFileSearchDispatches::class)->handle())->toBe(0);
    Bus::assertDispatched(AdvanceFileSearchPreparation::class, function ($job) use ($preparation) {
        expect(DB::transactionLevel())->toBe(0);
        $lease = app(FileSearchProviderLock::class)->acquire($preparation->getAttribute('provider_project_key'));
        $lease->release();

        return $job->runId === $preparation->run_id;
    });
    Http::assertSentCount(2);
});

test('session lost after committed start confirmation is quarantined by manual recovery without another POST', function () {
    $preparation = c4Preparation();
    c4Fake();
    FileSearchOperation::created(function ($operation) {
        if ($operation->kind->value === 'start_upload' && $operation->state->value === 'confirmed') {
            DB::afterCommit(fn () => throw new RuntimeException('synthetic process lost its session'));
        }
    });
    try {
        c4Due($preparation);
        c4Job($preparation);
    } finally {
        Event::forget('eloquent.created: '.FileSearchOperation::class);
    }
    expect($preparation->fresh()->getAttribute('lease_token'))->not->toBeNull();
    app(FileSearchDocumentClock::class)->elapsed += 76;
    app(RecoverFileSearchDispatches::class)->handle();
    c4Job($preparation);
    expect($preparation->fresh()->preparation_status->value)->toBe('needs_review')
        ->and($preparation->fresh()->providerControl->getAttribute('pause_code'))->toBe('document_uncertain');
    expect(app('c4.calls')->count())->toBe(1);
});

test('a dispatched GET without persisted result survives worker loss and still consumes its attempt', function () {
    $preparation = c4Preparation();
    c4Fake();
    c4Due($preparation);
    c4Job($preparation);
    FileSearchOperation::creating(function ($operation) {
        if ($operation->kind->value === 'get_operation' && in_array($operation->state->value, ['confirmed', 'rejected'])) {
            throw new RuntimeException('synthetic read persistence unavailable');
        }
    });
    try {
        c4Due($preparation);
        c4Job($preparation);
    } finally {
        Event::forget('eloquent.creating: '.FileSearchOperation::class);
    }
    expect($preparation->fresh()->getAttribute('lease_token'))->not->toBeNull();
    app(FileSearchDocumentClock::class)->elapsed += 76;
    app(RecoverFileSearchDispatches::class)->handle();
    expect(FileSearchOperation::where('error_code', 'document_read_result_lost')->count())->toBe(1);
    c4Due($preparation);
    c4Job($preparation);
    expect(FileSearchOperation::where('kind', 'get_operation')->where('state', 'dispatched')->count())->toBe(2)
        ->and(FileSearchOperation::where('kind', 'start_upload')->where('state', 'dispatched')->count())->toBe(1);
});

test('changed private original prevents any provider request', function () {
    $preparation = c4Preparation();
    $document = $preparation->run->runDocuments()->first()->document;
    Storage::disk('documents')->put($document->private_path, 'changed synthetic PDF');
    c4Fake();
    c4Due($preparation);
    expect(fn () => c4Job($preparation))->toThrow(FileSearchCoordinationException::class, 'document_preparation_blocked');
    Http::assertNothingSent();
});

test('provider pause capacity and future scheduling prevent upload without requeue recursion', function (string $reason) {
    $preparation = c4Preparation();
    c4Fake();
    if ($reason !== 'future') {
        c4Due($preparation);
    }
    if ($reason === 'pause') {
        $control = $preparation->providerControl;
        $control->forceFill(['pause_code' => 'manual_review'])->save();
    }
    if ($reason === 'capacity') {
        // Two upload intents must fit together before starting either POST.
        $policy = $preparation->execution_policy_snapshot;
        $policy['max_requests_per_preparation'] = 12;
        DB::table('run_file_search')->where('run_id', $preparation->run_id)->update(['execution_policy_snapshot' => json_encode($policy)]);
        DB::table('file_search_provider_controls')->update(['policy_snapshot' => json_encode($policy)]);
        config(['file_search.operational_policy' => $policy]);
        $selected = $preparation->documents()->first();
        for ($i = 0; $i < 10; $i++) {
            DB::transaction(function () use ($preparation, $selected, $i) {
                $intent = (new FileSearchOperation)->forceFill([
                    'run_id' => $preparation->run_id, 'run_document_id' => $selected->run_document_id,
                    'event_key' => (string) Str::uuid(), 'subject_key' => 'document:'.$selected->run_document_id,
                    'kind' => 'get_document', 'state' => 'prepared', 'request_fingerprint' => hash('sha256', 'synthetic-reservation-'.$i),
                ]);
                $intent->save();
            });
        }
    }
    Bus::fake();
    if ($reason === 'capacity') {
        expect(fn () => c4Job($preparation))->toThrow(FileSearchCoordinationException::class);
    } else {
        c4Job($preparation);
    }
    Http::assertNothingSent();
    Bus::assertNothingDispatched();
})->with(['pause', 'future', 'capacity']);

test('a mismatched remote document or failed provider state never becomes active', function (bool $foreign) {
    $preparation = c4Preparation();
    c4Fake(function ($kind, $request, $id) use ($foreign) {
        return $kind === 'get_document' ? Http::response(['name' => 'fileSearchStores/'.($foreign ? 'other' : 'synthetic-c4').'/documents/doc-'.$id, 'state' => $foreign ? 'STATE_ACTIVE' : 'STATE_FAILED']) : null;
    });
    for ($i = 0; $i < 3; $i++) {
        c4Due($preparation);
        c4Job($preparation);
    }
    expect($preparation->documents()->where('status', 'active')->count())->toBe(0)->and($preparation->fresh()->preparation_status->value)->toBe('needs_review');
})->with([true, false]);

test('the twelve read ceiling is shared by operation polling and document activation checks', function () {
    $preparation = c4Preparation();
    $operationReads = 0;
    c4Fake(function ($kind, $request, $id) use (&$operationReads) {
        if ($kind === 'get_operation' && ++$operationReads < 6) {
            return Http::response(['name' => 'fileSearchStores/synthetic-c4/upload/operations/op-'.$id]);
        }
        if ($kind === 'get_document') {
            return Http::response(['name' => 'fileSearchStores/synthetic-c4/documents/doc-'.$id, 'state' => 'STATE_PENDING']);
        }

        return null;
    });
    for ($i = 0; $i < 14; $i++) {
        c4Due($preparation);
        c4Job($preparation);
    }
    expect(FileSearchOperation::where('kind', 'get_operation')->where('state', 'dispatched')->count())->toBe(6)
        ->and(FileSearchOperation::where('kind', 'get_document')->where('state', 'dispatched')->count())->toBe(6)
        ->and($preparation->fresh()->preparation_status->value)->toBe('needs_review');
    Http::assertSentCount(14);
});

test('a revoked or expired lease during finalization cannot confirm a remote operation', function (bool $revoke) {
    $preparation = c4Preparation();
    c4Fake(function ($kind) use ($revoke, $preparation) {
        if ($kind === 'finish_upload') {
            if ($revoke) {
                DB::table('file_search_provider_controls')->update(['busy_run_id' => null, 'busy_intent_id' => null, 'busy_token' => null, 'busy_since' => null]);
                DB::table('run_file_search')->where('run_id', $preparation->run_id)->update(['lease_token' => null, 'lease_expires_at' => null]);
            } else {
                app(FileSearchDocumentClock::class)->elapsed += 76;
            }
        }

        return null;
    });
    c4Due($preparation);
    c4Job($preparation);
    c4Job($preparation);
    expect(FileSearchOperation::where('kind', 'finish_upload')->whereIn('state', ['confirmed', 'awaiting_remote'])->count())->toBe(0)
        ->and($preparation->documents()->whereNotNull('remote_operation_name')->count())->toBe(0)
        ->and(app('c4.calls')->count())->toBe(2);
})->with([true, false]);

test('C4 cannot use a concrete upload endpoint exempted from stray-request protection', function () {
    $preparation = c4Preparation();
    c4Fake();
    Http::allowStrayRequests(['https://generativelanguage.googleapis.com/upload/*']);
    c4Due($preparation);
    c4Job($preparation);
    expect(app('c4.calls')->count())->toBe(0)->and($preparation->fresh()->preparation_status->value)->toBe('needs_review');
});

test('explicit document simulation permission is required for the new profile and job', function () {
    $preparation = c4Preparation();
    config(['file_search.simulate_document_preparation' => false]);
    expect(fn () => AnalysisConfiguration::documentSimulation())->toThrow(FileSearchCoordinationException::class);
    c4Fake();
    c4Due($preparation);
    c4Job($preparation);
    Http::assertNothingSent();
});

test('synchronous document recovery dispatch observes commit and physical unlock and never recurses early', function () {
    $preparation = c4Preparation();
    c4Fake();
    c4Due($preparation);
    c4Job($preparation);
    c4Due($preparation);
    Bus::shouldReceive('dispatch')->once()->andReturnUsing(function ($job) use ($preparation) {
        expect(DB::transactionLevel())->toBe(0);
        $lease = app(FileSearchProviderLock::class)->acquire($preparation->getAttribute('provider_project_key'));
        $lease->release();
        $job->handle(app(LocalPreparationWork::class));

        return null;
    });
    expect(app(RecoverFileSearchDispatches::class)->handle())->toBe(1);
    Http::assertSentCount(2);
});

test('revoked read possession cannot publish its response and recovery counts it without leaving an open read', function () {
    $preparation = c4Preparation();
    $revoked = false;
    c4Fake(function ($kind) use (&$revoked, $preparation) {
        if ($kind === 'get_operation' && ! $revoked) {
            $revoked = true;
            DB::table('file_search_provider_controls')->update(['busy_run_id' => null, 'busy_intent_id' => null, 'busy_token' => null, 'busy_since' => null]);
            DB::table('run_file_search')->where('run_id', $preparation->run_id)->update(['lease_token' => null, 'lease_expires_at' => null]);
        }

        return null;
    });
    c4Due($preparation);
    c4Job($preparation);
    c4Due($preparation);
    c4Job($preparation);
    c4Job($preparation);
    expect(FileSearchOperation::where('error_code', 'document_read_result_lost')->count())->toBe(1);
    c4Due($preparation);
    c4Job($preparation);
    expect(FileSearchOperation::where('kind', 'get_operation')->where('state', 'dispatched')->count())->toBe(2)
        ->and($preparation->documents()->whereNotNull('remote_document_name')->count())->toBe(1)
        ->and(FileSearchOperation::whereNull('intent_id')->where('kind', 'get_operation')->whereDoesntHave('observations', fn ($query) => $query->whereIn('state', ['confirmed', 'rejected']))->count())->toBe(0);
});

test('handoff recovery initializes first PDF after store confirmation without initial C4 scheduling', function () {
    $preparation = c4Preparation(interruptedHandoff: true);
    expect($preparation->getAttribute('next_action_at'))->toBeNull()
        ->and($preparation->getAttribute('lease_token'))->toBeNull()
        ->and($preparation->documents()->where('status', 'pending')->count())->toBe(5)
        ->and($preparation->operations()->whereNotNull('run_document_id')->count())->toBe(0)
        ->and($preparation->operations()->where('kind', 'create_store')->where('state', 'confirmed')->count())->toBe(1);
    Bus::fake();
    c4Fake();

    expect(app(RecoverFileSearchDispatches::class)->handle())->toBe(1);
    $next = $preparation->fresh()->getAttribute('next_action_at');
    expect($next->gt(app(FileSearchDocumentClock::class)->now()))->toBeTrue()
        ->and(app(RecoverFileSearchDispatches::class)->handle())->toBe(0)
        ->and($preparation->fresh()->getAttribute('next_action_at')->equalTo($next))->toBeTrue();
    Bus::assertDispatchedTimes(AdvanceFileSearchPreparation::class, 1);
    Http::assertNothingSent();

    c4Due($preparation);
    c4Job($preparation);
    expect($preparation->documents()->where('status', 'indexing')->count())->toBe(1)
        ->and($preparation->operations()->where('kind', 'create_store')->where('state', 'dispatched')->count())->toBe(1)
        ->and($preparation->fresh()->preparation_status->value)->toBe('indexing')
        ->and($preparation->run->fresh()->status->value)->toBe('queued');
    Http::assertSentCount(2);
});

function c4HandoffDocumentIntent(RunFileSearch $preparation, bool $uncertain = false): void
{
    DB::transaction(function () use ($preparation, $uncertain) {
        $document = $preparation->documents()->firstOrFail();
        $intent = (new FileSearchOperation)->forceFill([
            'run_id' => $preparation->run_id, 'run_document_id' => $document->run_document_id,
            'event_key' => (string) Str::uuid(), 'subject_key' => 'document:'.$document->run_document_id,
            'kind' => 'start_upload', 'state' => 'prepared', 'request_fingerprint' => hash('sha256', 'synthetic-handoff-intent'),
            'remote_store_name' => $preparation->remote_store_name,
        ]);
        $intent->save();
        if ($uncertain) {
            foreach (['dispatched', 'uncertain'] as $state) {
                (new FileSearchOperation)->forceFill([
                    'run_id' => $preparation->run_id, 'run_document_id' => $document->run_document_id,
                    'intent_id' => $intent->id, 'event_key' => (string) Str::uuid(),
                    'subject_key' => 'document:'.$document->run_document_id, 'kind' => 'start_upload', 'state' => $state,
                    'error_code' => $state === 'uncertain' ? 'synthetic_outcome_unknown' : null,
                    'remote_store_name' => $preparation->remote_store_name,
                ])->save();
            }
        }
    });
}

test('handoff recovery excludes missing opt-in incompatible history document work and active leases', function (string $case) {
    $preparation = c4Preparation(compatible: $case !== 'historical_profile', interruptedHandoff: true);
    $snapshot = $preparation->run->configuration_snapshot;
    if ($case === 'c3_without_opt_in') {
        config(['file_search.simulate_document_preparation' => false]);
    } elseif (in_array($case, ['document_intent', 'uncertain_mutation'])) {
        c4HandoffDocumentIntent($preparation, $case === 'uncertain_mutation');
    } elseif ($case === 'document_not_pending') {
        $preparation->documents()->firstOrFail()->forceFill(['status' => 'failed', 'error_code' => 'synthetic_failure'])->save();
    } elseif ($case === 'policy_incompatible') {
        config(['file_search.operational_policy.min_request_interval_seconds' => 2]);
    } elseif ($case === 'active_lease') {
        $now = app(FileSearchDocumentClock::class)->now();
        $token = (string) Str::uuid();
        $preparation->forceFill(['lease_token' => $token, 'lease_expires_at' => $now->addSeconds(75), 'updated_at' => $now])->save();
        $preparation->providerControl->forceFill([
            'busy_run_id' => $preparation->run_id, 'busy_intent_id' => $preparation->operations()->whereNull('intent_id')->firstOrFail()->id,
            'busy_token' => $token, 'busy_since' => $now, 'updated_at' => $now,
        ])->save();
    }
    $events = $preparation->operations()->count();
    Bus::fake();
    c4Fake();
    expect(app(RecoverFileSearchDispatches::class)->handle())->toBe(0);
    if ($case === 'c3_without_opt_in') {
        expect(fn () => app(FileSearchAdmission::class)->scheduleDocuments($preparation->run_id, recover: true))->toThrow(FileSearchCoordinationException::class);
    } else {
        // Exercise the locked scheduling guard too, even when SQL selection excluded it.
        expect(app(FileSearchAdmission::class)->scheduleDocuments($preparation->run_id, recover: true))->toBeFalse();
    }
    expect($preparation->fresh()->getAttribute('next_action_at'))->toBeNull()
        ->and($preparation->operations()->count())->toBe($events)
        ->and($preparation->run->fresh()->configuration_snapshot)->toBe($snapshot);
    Bus::assertNothingDispatched();
    Http::assertNothingSent();
})->with(['c3_without_opt_in', 'historical_profile', 'document_intent', 'uncertain_mutation', 'document_not_pending', 'policy_incompatible', 'active_lease']);

test('handoff recovery revalidates stale candidates after competing scheduling or document mutation', function (bool $competingRecovery) {
    $preparation = c4Preparation(interruptedHandoff: true);
    Bus::fake();
    c4Fake();
    $interleaved = false;
    $scheduled = false;
    // Run after the candidates have been fetched but before scheduling consumes them.
    DB::listen(function ($event) use (&$interleaved, &$scheduled, $preparation, $competingRecovery) {
        if (! $interleaved && str_contains($event->sql, 'order by next_action_at ASC NULLS LAST')) {
            $interleaved = true;
            if ($competingRecovery) {
                $scheduled = app(FileSearchAdmission::class)->scheduleDocuments($preparation->run_id, recover: true);
            } else {
                c4HandoffDocumentIntent($preparation);
            }
        }
    });
    expect(app(RecoverFileSearchDispatches::class)->handle())->toBe(0)->and($interleaved)->toBeTrue();
    if ($competingRecovery) {
        expect($scheduled)->toBeTrue()->and($preparation->fresh()->getAttribute('next_action_at'))->not->toBeNull();
        Bus::assertDispatchedTimes(AdvanceFileSearchPreparation::class, 1);
    } else {
        expect($preparation->fresh()->getAttribute('next_action_at'))->toBeNull();
        Bus::assertNothingDispatched();
    }
    expect(app(RecoverFileSearchDispatches::class)->handle())->toBe(0);
    Http::assertNothingSent();
})->with([true, false]);

test('handoff recovery dispatches its initial job only after commit and releasing the provider lock', function () {
    $preparation = c4Preparation(interruptedHandoff: true);
    c4Fake();
    Bus::shouldReceive('dispatch')->once()->andReturnUsing(function ($job) use ($preparation) {
        expect(DB::transactionLevel())->toBe(0)->and($preparation->fresh()->getAttribute('next_action_at'))->not->toBeNull();
        $lease = app(FileSearchProviderLock::class)->acquire($preparation->getAttribute('provider_project_key'));
        $lease->release();
        // A synchronous driver delivers early; it must not upload or recursively dispatch.
        $job->handle(app(LocalPreparationWork::class));

        return null;
    });
    expect(app(RecoverFileSearchDispatches::class)->handle())->toBe(1);
    Http::assertNothingSent();
});

test('historical document continuation uses database delivery without losing subsecond eligibility', function (int $microseconds) {
    $preparation = c4Preparation();
    $snapshot = $preparation->execution_policy_snapshot;
    $run = $preparation->run->getAttributes();
    c4Fake();
    $clock = app(FileSearchDocumentClock::class);
    $exact = $clock->now()->startOfSecond()->addSeconds(20)->addMicroseconds($microseconds);
    $preparation->forceFill(['next_action_at' => $exact])->save();
    $preparation->providerControl->forceFill(['next_request_at' => $exact])->save();
    config(['queue.default' => 'database', 'queue.connections.database.queue' => 'historical-precision']);
    Bus::swap(Bus::getFacadeRoot()->dispatcher);
    LocalPreparationWork::dispatch($preparation->run_id, $exact);
    $row = DB::table('jobs')->sole();
    expect($row->available_at)->toBe($exact->getTimestamp() + ($microseconds === 0 ? 0 : 1))
        ->and($preparation->fresh()->getAttribute('next_action_at')->equalTo($exact))->toBeTrue();
    $delivery = CarbonImmutable::createFromTimestampUTC($row->available_at);
    $clock->elapsed = $clock->base->diffInSeconds($delivery->subSecond(), false);
    Carbon::setTestNow($clock->now());
    $connection = app('queue')->connection('database');
    expect($connection->pop())->toBeNull();
    $clock->elapsed = $clock->base->diffInSeconds($delivery, false);
    Carbon::setTestNow($clock->now());
    $reserved = $connection->pop();
    expect($reserved)->not->toBeNull();
    $reserved->fire();
    expect($reserved->isDeleted())->toBeTrue()
        ->and(DB::table('jobs')->count())->toBe(1)
        ->and($preparation->documents()->whereNotNull('remote_operation_name')->count())->toBe(1)
        ->and($preparation->fresh()->execution_policy_snapshot)->toEqual($snapshot)
        ->and($preparation->run->fresh()->getAttributes())->toEqual($run);
    Http::assertSentCount(2);
    Carbon::setTestNow(null);
})->with(['exact second' => 0, 'fractional second' => 900000]);

test('provisional upload identities survive successive pending GETs until explicit completion then document activation', function () {
    $p = c4Preparation();
    $polls = 0;
    c4Fake(function ($kind, $request, $id) use (&$polls) {
        $store = 'fileSearchStores/synthetic-c4';
        $name = $store.'/upload/operations/op-'.$id;
        $response = ['parent' => $store, 'documentName' => $store.'/documents/doc-'.$id];
        if ($kind === 'finish_upload') {
            return Http::response(['name' => $name, 'response' => $response], 200, ['X-Goog-Upload-Status' => 'final']);
        }
        if ($kind === 'get_operation') {
            expect($request->url())->toBe('https://generativelanguage.googleapis.com/v1beta/'.$name);
            expect(FileSearchOperation::whereNull('intent_id')->where('kind', $kind)->latest('id')->firstOrFail()->remote_resource_name)->toBe($name);
            $polls++;

            return Http::response(['name' => $name, ...match ($polls) {
                1 => ['response' => $response], 2 => [], 3 => ['done' => false],
                default => ['done' => true, 'response' => $response],
            }]);
        }

        return null;
    });
    for ($i = 0; $i < 5; $i++) {
        c4Due($p);
        c4Job($p);
        $doc = $p->documents()->whereNotNull('remote_operation_name')->firstOrFail();
        expect($doc->remote_document_name)->toBe('fileSearchStores/synthetic-c4/documents/doc-'.$doc->run_document_id)
            ->and($doc->status->value)->toBe('indexing')->and($doc->active_at)->toBeNull()->and($doc->provider_state)->toBeNull();
        expect($doc->operations()->where('kind', 'finish_upload')->where('state', 'confirmed')->exists())->toBe($i === 4);
        expect($doc->operations()->where('kind', 'get_document')->exists())->toBeFalse();
    }
    c4Due($p);
    c4Job($p);
    expect($doc->fresh()->status->value)->toBe('active')->and($polls)->toBe(4);
    expect($doc->operations()->where('kind', 'finish_upload')->where('state', 'dispatched')->count())->toBe(1);
    Http::assertSentCount(7);
});

test('provisional upload identity conflict preserves original binding and never repeats finalize', function (string $conflict, bool $done) {
    $p = c4Preparation();
    c4Fake(function ($kind, $request, $id) use ($conflict, $done) {
        $store = 'fileSearchStores/synthetic-c4';
        if (! in_array($kind, ['finish_upload', 'get_operation'], true)) {
            return null;
        }
        $payload = ['name' => $store.'/upload/operations/op-'.$id,
            'response' => ['parent' => $store, 'documentName' => $store.'/documents/doc-'.$id]];
        if ($kind === 'get_operation') {
            if ($conflict === 'document') {
                $payload['response']['documentName'] = $store.'/documents/other';
            } else {
                $payload['name'] = $store.'/upload/operations/other';
            }
            if ($done) {
                $payload['done'] = true;
            }
        }

        return Http::response($payload, 200, ['X-Goog-Upload-Status' => 'final']);
    });
    c4Due($p);
    c4Job($p);
    $doc = $p->documents()->whereNotNull('remote_operation_name')->firstOrFail();
    $binding = [$doc->remote_operation_name, $doc->remote_document_name];
    c4Due($p);
    c4Job($p);
    c4Job($p);
    expect($p->fresh()->preparation_status->value)->toBe('needs_review')
        ->and([$doc->fresh()->remote_operation_name, $doc->fresh()->remote_document_name])->toBe($binding)
        ->and($doc->operations()->where('kind', 'finish_upload')->where('state', 'confirmed')->exists())->toBeFalse()
        ->and($doc->operations()->where('kind', 'finish_upload')->where('state', 'dispatched')->count())->toBe(1);
    Http::assertSentCount(3);
})->with(['document', 'operation'])->with([false, true]);

test('provisional upload without explicit completion exhausts polls or deadline without activation or resend', function (bool $deadline) {
    $p = c4Preparation();
    c4Fake(function ($kind, $request, $id) {
        $store = 'fileSearchStores/synthetic-c4';
        if (! in_array($kind, ['finish_upload', 'get_operation'], true)) {
            return null;
        }

        return Http::response(['name' => $store.'/upload/operations/op-'.$id,
            'response' => ['parent' => $store, 'documentName' => $store.'/documents/doc-'.$id]], 200, ['X-Goog-Upload-Status' => 'final']);
    });
    c4Due($p);
    c4Job($p);
    $doc = $p->documents()->whereNotNull('remote_operation_name')->firstOrFail();
    if ($deadline) {
        app(FileSearchDocumentClock::class)->elapsed += 301;
    }
    for ($i = 0; $i < 14; $i++) {
        c4Due($p);
        c4Job($p);
    }
    expect($p->fresh()->preparation_status->value)->toBe('needs_review')
        ->and($doc->fresh()->active_at)->toBeNull()->and($doc->fresh()->remote_document_name)->not->toBeNull()
        ->and($doc->operations()->where('kind', 'finish_upload')->where('state', 'dispatched')->count())->toBe(1)
        ->and($doc->operations()->where('kind', 'finish_upload')->where('state', 'confirmed')->exists())->toBeFalse()
        ->and($doc->operations()->where('kind', 'get_document')->exists())->toBeFalse()
        ->and($doc->operations()->where('kind', 'get_operation')->where('state', 'dispatched')->count())->toBe($deadline ? 0 : 12);
    Http::assertSentCount($deadline ? 2 : 14);
})->with([false, true]);
