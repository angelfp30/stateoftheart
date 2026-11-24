<?php

use App\Actions\CreateAnalysisRun;
use App\Actions\RecoverFileSearchDispatches;
use App\Actions\RequestFileSearchPreparation;
use App\Jobs\AdvanceFileSearchPreparation;
use App\Models\FileSearchOperation;
use App\Models\RunFileSearch;
use App\Services\Analysis\AnalysisConfiguration;
use App\Services\FileSearch\FileSearchCoordinationException;
use App\Services\FileSearch\FileSearchDocumentClock;
use App\Services\FileSearch\FileSearchProviderLock;
use App\Services\FileSearch\LocalPreparationWork;
use App\Services\FileSearch\OperationalPolicy;
use App\Services\FileSearch\VerificationCheckpoint;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\AnalysisRunFixtures;
use Tests\Support\InventorySimulationClock;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(DatabaseMigrations::class);

beforeEach(function () {
    Storage::fake('documents', ['throw' => true]);
    Bus::fake();
    Http::swap(new Factory);
    Http::preventStrayRequests();
    config([
        'file_search.simulate_store_creation' => true, 'file_search.simulate_document_preparation' => true,
        'file_search.simulate_inventory_verification' => true,
        'file_search.allow_real' => true, 'file_search.api_key' => 'synthetic-c6-secret',
        'file_search.provider_project_key' => 'projects/123456789012',
        'file_search.operational_policy' => OperationalPolicy::inventorySimulation(),
    ]);
});

afterEach(fn () => Date::setTestNow(null));

function c6Job(RunFileSearch $preparation): void
{
    (new AdvanceFileSearchPreparation($preparation->run_id))->handle(app(LocalPreparationWork::class));
}

function c6Due(RunFileSearch $preparation): void
{
    $clock = app(FileSearchDocumentClock::class);
    $next = $preparation->fresh()->getAttribute('next_action_at');
    if ($next !== null) {
        $clock->elapsed += max(0, $clock->now()->diffInSeconds($next, false));
    }
}

function c6Preparation(bool $historical = false, bool $maximumPolling = false): RunFileSearch
{
    if ($historical) {
        config(['file_search.simulate_inventory_verification' => false,
            'file_search.operational_policy.max_requests_per_preparation' => 80,
            'file_search.operational_policy.max_requests_per_window' => 100,
            'file_search.operational_policy.request_window_seconds' => 1800,
            'file_search.operational_policy.preparation_window_seconds' => 1800]);
    }
    $project = AnalysisRunFixtures::project();
    $configuration = AnalysisConfiguration::documentSimulation();
    $configuration['indexing_enabled'] = true;
    $run = app(CreateAnalysisRun::class)->handle($project->user, $project, array_reverse(AnalysisRunFixtures::ids($project)), (string) Str::uuid(), $configuration);
    $preparation = app(RequestFileSearchPreparation::class)->handle($project->user, $run);
    app()->instance(FileSearchDocumentClock::class, new InventorySimulationClock(CarbonImmutable::parse(DB::selectOne('select clock_timestamp() as instant')->instant)));
    // Exercise the real initial 300-second scheduling delay.
    c6Due($preparation);
    Http::fake(['*' => Http::response(['name' => 'fileSearchStores/synthetic-c6'])]);
    c6Job($preparation);
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake(function ($request) use ($preparation, $maximumPolling) {
        expect(DB::transactionLevel())->toBe(0);
        $kind = $request->hasHeader('X-Goog-Upload-Protocol') ? 'start_upload'
            : ($request->method() === 'POST' ? 'finish_upload' : (str_contains($request->url(), '/operations/') ? 'get_operation' : 'get_document'));
        $intent = FileSearchOperation::whereNull('intent_id')->where('kind', $kind)->latest('id')->firstOrFail();
        $id = $intent->run_document_id;
        $store = $preparation->fresh()->remote_store_name;

        return match ($kind) {
            'start_upload' => Http::response('', 200, ['X-Goog-Upload-URL' => 'https://generativelanguage.googleapis.com/upload/v1beta/'.$store.':uploadToFileSearchStore?upload_id=doc-'.$id]),
            'finish_upload' => Http::response(['name' => $store.'/upload/operations/op-'.$id], 200, ['X-Goog-Upload-Status' => 'final']),
            'get_operation' => $maximumPolling && $preparation->operations()->where('run_document_id', $id)->where('kind', 'get_operation')->where('state', 'dispatched')->count() < 11
                ? Http::response(['name' => $store.'/upload/operations/op-'.$id])
                : Http::response(['name' => $store.'/upload/operations/op-'.$id, 'done' => true, 'response' => ['documentName' => $store.'/documents/doc-'.$id]]),
            'get_document' => Http::response(['name' => $store.'/documents/doc-'.$id, 'state' => 'STATE_ACTIVE']),
        };
    });
    for ($i = 0; $i < ($maximumPolling ? 65 : 15); $i++) {
        c6Due($preparation);
        c6Job($preparation);
    }
    expect($preparation->fresh()->preparation_status->value)->toBe('indexing')
        ->and($preparation->documents()->where('status', 'active')->count())->toBe(5);
    Http::assertSentCount($maximumPolling ? 70 : 20);
    config(['file_search.simulate_inventory_verification' => true]);
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Bus::fake();

    return $preparation->fresh();
}

function c6Rows(RunFileSearch $preparation): array
{
    return $preparation->documents()->orderByDesc('run_document_id')->get()->map(fn ($document) => [
        'name' => $document->remote_document_name, 'state' => 'STATE_ACTIVE',
    ])->all();
}

function c6Fake(RunFileSearch $preparation, ?Closure $inventory = null): void
{
    Http::fake(function ($request, $options) use ($preparation, $inventory) {
        expect(DB::transactionLevel())->toBe(0)->and($request->method())->toBe('GET')
            ->and($options['timeout'])->toBe(15)->and($options['connect_timeout'])->toBe(5);
        $kind = str_contains($request->url(), '/documents?') ? 'list_documents' : 'get_store';
        $intent = $preparation->operations()->whereNull('intent_id')->where('kind', $kind)->reorder()->latest('id')->firstOrFail();
        expect($intent->observations()->latest('id')->first()->state->value)->toBe('dispatched');

        return $kind === 'get_store' ? Http::response(['name' => $preparation->remote_store_name])
            : ($inventory === null ? Http::response(['documents' => c6Rows($preparation)]) : $inventory($request));
    });
}

function c6Step(RunFileSearch $preparation): void
{
    c6Due($preparation);
    c6Job($preparation);
}

test('five PDFs reach ready only after exact paginated inventory and remain queued without reopening originals', function () {
    $preparation = c6Preparation();
    $checkpoint = $preparation->getAttribute('verification_checkpoint');
    expect($checkpoint['phase'])->toBe('store')->and($checkpoint['page_count'])->toBe(0)
        ->and($preparation->getAttribute('next_action_at'))->not->toBeNull();
    // Verification must not reopen the originals or invoke the F1 preparation request.
    $this->mock(RequestFileSearchPreparation::class)->shouldNotReceive('handle');
    $rows = c6Rows($preparation);
    c6Fake($preparation, function ($request) use ($rows) {
        return isset($request['pageToken']) ? Http::response(['documents' => array_slice($rows, 2)])
            : Http::response(['documents' => array_slice($rows, 0, 2), 'nextPageToken' => 'synthetic-next']);
    });
    c6Step($preparation);
    expect($preparation->fresh()->getAttribute('verification_checkpoint')['phase'])->toBe('inventory');
    c6Step($preparation);
    expect($preparation->fresh()->preparation_status->value)->toBe('indexing');
    c6Step($preparation);
    $ready = $preparation->fresh();
    expect($ready->preparation_status->value)->toBe('ready')->and($ready->ready_at)->not->toBeNull()
        ->and($ready->getAttribute('next_action_at'))->toBeNull()->and($ready->getAttribute('lease_token'))->toBeNull()
        ->and($ready->run->status->value)->toBe('queued')->and($ready->run->started_at)->toBeNull()
        ->and($ready->getAttribute('verification_checkpoint')['page_count'])->toBe(2);
    VerificationCheckpoint::assertEvidence($ready, complete: true);
    c6Job($preparation);
    Http::assertSentCount(3);
    expect($preparation->operations()->whereNull('intent_id')->where('kind', 'start_upload')->count())->toBe(5);
    Bus::assertDispatched(AdvanceFileSearchPreparation::class, function ($job) use ($preparation) {
        expect(DB::transactionLevel())->toBe(0);
        $lease = app(FileSearchProviderLock::class)->acquire($preparation->getAttribute('provider_project_key'));
        $lease->release();

        return $job->runId === $preparation->run_id;
    });
});

test('historical interrupted handoff and lost dispatch are recovered without resetting snapshots or requested_at', function () {
    $preparation = c6Preparation(historical: true);
    $before = $preparation->only(['requested_at', 'execution_policy_snapshot']);
    expect($preparation->getAttribute('verification_checkpoint'))->toBeNull()->and($preparation->getAttribute('next_action_at'))->toBeNull();
    c6Fake($preparation);
    expect(app(RecoverFileSearchDispatches::class)->handle())->toBe(1);
    expect($preparation->fresh()->only(['requested_at', 'execution_policy_snapshot']))->toEqual($before);
    c6Due($preparation);
    // Drop the queue delivery and recover from the persisted due date again.
    Bus::fake();
    expect(app(RecoverFileSearchDispatches::class)->handle())->toBe(1)
        ->and(app(RecoverFileSearchDispatches::class)->handle())->toBe(0);
    c6Step($preparation);
    c6Step($preparation);
    expect($preparation->fresh()->preparation_status->value)->toBe('ready');
    Http::assertSentCount(2);
});

test('synthetic policy covers maximum C4 polling ten pages and four lost reads without spending cleanup reserve', function () {
    $preparation = c6Preparation(maximumPolling: true);
    $reads = 0;
    $page = 0;
    Http::fake(function ($request) use ($preparation, &$reads, &$page) {
        expect($request->method())->toBe('GET')->and(DB::transactionLevel())->toBe(0);
        if (++$reads <= 4) {
            throw new ConnectionException('synthetic read lost');
        }
        if (! str_contains($request->url(), '/documents?')) {
            return Http::response(['name' => $preparation->remote_store_name]);
        }
        $page++;

        return Http::response(['documents' => $page === 1 ? c6Rows($preparation) : [],
            ...($page < 10 ? ['nextPageToken' => 'cursor-'.$page] : [])]);
    });
    // Even five complete 300-second windows plus initial delay/creation leave room.
    $clock = app(FileSearchDocumentClock::class);
    $clock->elapsed = $clock->base->diffInSeconds($preparation->getAttribute('requested_at')->addSeconds(1900), false);
    for ($i = 0; $i < 15; $i++) {
        c6Step($preparation);
    }
    expect($preparation->fresh()->preparation_status->value)->toBe('ready')
        ->and($preparation->operations()->whereNull('intent_id')->whereHas('observations', fn ($query) => $query->where('state', 'dispatched'))->count())->toBe(86)
        ->and($preparation->execution_policy_snapshot['cleanup_request_reserve'])->toBe(20);
    expect($reads)->toBe(15);
    // Laravel records only callbacks that returned a response; four threw before one.
    Http::assertSentCount(11);
});

test('a process lost immediately after final activation leaves checkpoint and scheduling in the committed transaction', function () {
    RunFileSearch::updated(function ($preparation) {
        if ($preparation->wasChanged('verification_checkpoint') && $preparation->getAttribute('verification_checkpoint')['phase'] === 'store') {
            DB::afterCommit(fn () => throw new RuntimeException('synthetic process lost after handoff commit'));
        }
    });
    try {
        c6Preparation();
    } finally {
        Event::forget('eloquent.updated: '.RunFileSearch::class);
    }
    $preparation = RunFileSearch::query()->firstOrFail();
    expect($preparation->documents()->where('status', 'active')->count())->toBe(5)
        ->and($preparation->getAttribute('verification_checkpoint')['phase'])->toBe('store')
        ->and($preparation->getAttribute('next_action_at'))->not->toBeNull()
        ->and($preparation->getAttribute('lease_token'))->toBeNull();
    c6Fake($preparation);
    c6Due($preparation);
    expect(app(RecoverFileSearchDispatches::class)->handle())->toBe(1);
    c6Step($preparation);
    c6Step($preparation);
    expect($preparation->fresh()->preparation_status->value)->toBe('ready');
});

test('handoff checkpoint survives queue dispatch failure after the last active document commits', function () {
    $preparation = c6Preparation();
    // Simulate an unavailable queue during the next continuation, after C6's store result commits.
    c6Fake($preparation);
    $dispatcher = Bus::getFacadeRoot();
    Bus::shouldReceive('dispatch')->once()->andThrow(new RuntimeException('synthetic dispatch unavailable'));
    c6Due($preparation);
    expect(fn () => c6Job($preparation))->toThrow(FileSearchCoordinationException::class);
    expect($preparation->fresh()->getAttribute('verification_checkpoint')['phase'])->toBe('inventory')
        ->and($preparation->fresh()->getAttribute('lease_token'))->toBeNull();
    Bus::swap($dispatcher);
    Bus::fake();
    c6Due($preparation);
    expect(app(RecoverFileSearchDispatches::class)->handle())->toBe(1);
    c6Step($preparation);
    expect($preparation->fresh()->preparation_status->value)->toBe('ready');
    Http::assertSentCount(2);
});

test('invalid inventory never establishes ready', function (string $case) {
    $preparation = c6Preparation();
    $rows = c6Rows($preparation);
    c6Fake($preparation, function () use ($case, $rows, $preparation) {
        return match ($case) {
            'missing' => Http::response(['documents' => array_slice($rows, 1)]),
            'duplicate' => Http::response(['documents' => [$rows[0], $rows[0]]]),
            'unexpected' => Http::response(['documents' => [...$rows, ['name' => $preparation->remote_store_name.'/documents/unknown', 'state' => 'STATE_ACTIVE']]]),
            'foreign' => Http::response(['documents' => [['name' => 'fileSearchStores/foreign/documents/doc', 'state' => 'STATE_ACTIVE']]]),
            'pending' => Http::response(['documents' => [array_replace($rows[0], ['state' => 'STATE_PENDING'])]]),
            'malformed' => Http::response(['documents' => 'invalid']),
        };
    });
    c6Step($preparation);
    $checkpoint = $preparation->fresh()->getAttribute('verification_checkpoint');
    c6Step($preparation);
    expect($preparation->fresh()->preparation_status->value)->toBe('needs_review')
        ->and($preparation->fresh()->ready_at)->toBeNull()
        ->and($preparation->fresh()->getAttribute('verification_checkpoint'))->toBe($checkpoint);
    c6Job($preparation);
    Http::assertSentCount(2);
})->with(['missing', 'duplicate', 'unexpected', 'foreign', 'pending', 'malformed']);

test('duplicates across pages and multi-page cursor cycles stop without advancing the checkpoint', function (bool $cycle) {
    $preparation = c6Preparation();
    $rows = c6Rows($preparation);
    $page = 0;
    c6Fake($preparation, function () use (&$page, $rows, $cycle) {
        $page++;

        return $cycle ? Http::response(['nextPageToken' => $page === 2 ? 'cursor-b' : 'cursor-a'])
            : Http::response(['documents' => [$rows[0]], 'nextPageToken' => $page === 1 ? 'cursor-a' : 'cursor-b']);
    });
    c6Step($preparation);
    c6Step($preparation);
    if ($cycle) {
        c6Step($preparation);
    }
    $checkpoint = $preparation->fresh()->getAttribute('verification_checkpoint');
    c6Step($preparation);
    expect($preparation->fresh()->preparation_status->value)->toBe('needs_review')
        ->and($preparation->fresh()->getAttribute('verification_checkpoint'))->toBe($checkpoint);
})->with([true, false]);

test('lost HTTP or local page persistence consumes a read without double advancement', function (string $case) {
    $preparation = c6Preparation();
    $lost = false;
    c6Fake($preparation, function () use (&$lost, $case, $preparation) {
        if (! $lost && $case === 'http') {
            $lost = true;
            throw new ConnectionException('synthetic read lost');
        }

        return Http::response(['documents' => c6Rows($preparation)]);
    });
    c6Step($preparation);
    $checkpoint = $preparation->fresh()->getAttribute('verification_checkpoint');
    if ($case !== 'http') {
        FileSearchOperation::creating(function ($operation) use (&$lost, $case) {
            if ($operation->kind->value === 'list_documents'
                && ($operation->state->value === 'confirmed' || ($case === 'worker' && $operation->state->value === 'rejected')) && ! $lost) {
                if ($case === 'persistence') {
                    $lost = true;
                }
                throw new RuntimeException('synthetic persistence unavailable');
            }
        });
    }
    try {
        c6Step($preparation);
    } finally {
        Event::forget('eloquent.creating: '.FileSearchOperation::class);
    }
    expect($preparation->fresh()->getAttribute('verification_checkpoint'))->toBe($checkpoint);
    if ($case === 'worker') {
        app(FileSearchDocumentClock::class)->elapsed += 76;
        expect(app(RecoverFileSearchDispatches::class)->handle())->toBe(1);
    }
    c6Step($preparation);
    expect($preparation->fresh()->preparation_status->value)->toBe('ready')
        ->and($preparation->fresh()->getAttribute('verification_checkpoint')['page_count'])->toBe(1)
        ->and($preparation->operations()->where('kind', 'list_documents')->where('state', 'dispatched')->count())->toBe(2)
        ->and($preparation->operations()->where('kind', 'list_documents')->where('state', 'confirmed')->count())->toBe(1);
    Http::assertSentCount($case === 'http' ? 2 : 3);
})->with(['http', 'persistence', 'worker']);

test('ordinary requests shared capacity or deadline exhaustion blocks historical verification without resetting limits', function (string $case) {
    $preparation = c6Preparation(historical: true);
    $requested = $preparation->getAttribute('requested_at');
    expect(app(RecoverFileSearchDispatches::class)->handle())->toBe(1);
    if ($case === 'window') {
        app(FileSearchDocumentClock::class)->elapsed += 1500;
    } else {
        // C4 maximum consumption, or another run's unresolved shared reservations.
        $count = $case === 'requests' ? 50 : 66;
        $reservationRunId = $preparation->run_id;
        if ($case === 'shared') {
            $project = AnalysisRunFixtures::project();
            $configuration = AnalysisConfiguration::documentSimulation();
            $configuration['indexing_enabled'] = true;
            $other = app(CreateAnalysisRun::class)->handle($project->user, $project, AnalysisRunFixtures::ids($project), (string) Str::uuid(), $configuration);
            $reservationRunId = app(RequestFileSearchPreparation::class)->handle($project->user, $other)->run_id;
        }
        for ($i = 0; $i < $count; $i++) {
            $intent = new FileSearchOperation;
            $intent->forceFill(['run_id' => $reservationRunId, 'event_key' => (string) Str::uuid(), 'subject_key' => 'store',
                'kind' => 'get_store', 'state' => 'prepared', 'request_fingerprint' => hash('sha256', 'old-'.$i), 'created_at' => now()])->save();
        }
    }
    c6Fake($preparation);
    c6Step($preparation);
    expect($preparation->fresh()->preparation_status->value)->toBe('needs_review')
        ->and($preparation->fresh()->getAttribute('error_code'))->toBe(match ($case) {
            'window' => 'verification_window_exhausted', 'requests' => 'verification_requests_exhausted',
            'shared' => 'verification_shared_capacity_exhausted',
        })->and($preparation->fresh()->getAttribute('requested_at')->equalTo($requested))->toBeTrue();
    Http::assertNothingSent();
})->with(['requests', 'window', 'shared']);

test('page bound and lost read allowance stop incomplete verification', function (bool $lost) {
    $preparation = c6Preparation();
    $page = 0;
    c6Fake($preparation, function () use (&$page, $lost) {
        if ($lost) {
            throw new ConnectionException('synthetic lost read');
        }

        return Http::response(['nextPageToken' => 'cursor-'.++$page]);
    });
    c6Step($preparation);
    for ($i = 0; $i < ($lost ? 6 : 10); $i++) {
        c6Step($preparation);
    }
    expect($preparation->fresh()->preparation_status->value)->toBe('needs_review')
        ->and($preparation->fresh()->getAttribute('error_code'))->toBe($lost ? 'verification_reads_exhausted' : 'verification_pages_exhausted')
        ->and($preparation->fresh()->ready_at)->toBeNull();
})->with([true, false]);

test('historical verification reserves a full job and continuation delay for every remaining read', function () {
    $preparation = c6Preparation(historical: true);
    expect(app(RecoverFileSearchDispatches::class)->handle())->toBe(1);
    $clock = app(FileSearchDocumentClock::class);
    // 950 seconds remain: enough for HTTP alone, below 15 * (55 + 10).
    $clock->elapsed = $clock->base->diffInSeconds($preparation->getAttribute('requested_at')->addSeconds(850), false);
    c6Fake($preparation);
    c6Step($preparation);
    expect($preparation->fresh()->preparation_status->value)->toBe('needs_review')
        ->and($preparation->fresh()->getAttribute('error_code'))->toBe('verification_window_exhausted');
    Http::assertNothingSent();
});

test('cleanup requested before or during the final read blocks ready and preserves previous evidence', function (bool $during) {
    $preparation = c6Preparation();
    c6Fake($preparation, function () use ($preparation, $during) {
        if ($during) {
            $preparation->fresh()->forceFill(['cleanup_status' => 'pending'])->save();
        }

        return Http::response(['documents' => c6Rows($preparation)]);
    });
    c6Step($preparation);
    $checkpoint = $preparation->fresh()->getAttribute('verification_checkpoint');
    if (! $during) {
        $preparation->fresh()->forceFill(['cleanup_status' => 'pending'])->save();
    }
    c6Due($preparation);
    if ($during) {
        c6Job($preparation);
    } else {
        expect(fn () => c6Job($preparation))->toThrow(FileSearchCoordinationException::class);
    }
    expect($preparation->fresh()->preparation_status->value)->toBe('indexing')
        ->and($preparation->fresh()->ready_at)->toBeNull()
        ->and($preparation->fresh()->getAttribute('verification_checkpoint'))->toBe($checkpoint);
    Http::assertSentCount($during ? 2 : 1);
})->with([true, false]);

test('local activation or a fabricated complete checkpoint cannot bypass journal evidence', function () {
    $preparation = c6Preparation();
    $checkpoint = $preparation->getAttribute('verification_checkpoint');
    $checkpoint = array_replace($checkpoint, ['phase' => 'inventory', 'page_count' => 1, 'next_position' => 6,
        'seen_run_document_ids' => $preparation->run->runDocuments()->pluck('id')->all(), 'last_checked_at' => $checkpoint['started_at']]);
    $preparation->forceFill(['verification_checkpoint' => $checkpoint, 'preparation_status' => 'ready', 'ready_at' => now()]);
    expect(fn () => $preparation->save())->toThrow(LogicException::class);
    Http::assertNothingSent();
});

test('a different store response or an expired final owner never publishes ready', function (bool $storeMismatch) {
    $preparation = c6Preparation();
    if ($storeMismatch) {
        Http::fake(['*' => Http::response(['name' => 'fileSearchStores/unexpected'])]);
    } else {
        c6Fake($preparation, function () use ($preparation) {
            $current = $preparation->fresh();
            $current->forceFill(['lease_expires_at' => app(FileSearchDocumentClock::class)->now()])->save();

            return Http::response(['documents' => c6Rows($preparation)]);
        });
        c6Step($preparation);
    }
    $checkpoint = $preparation->fresh()->getAttribute('verification_checkpoint');
    c6Step($preparation);
    expect($preparation->fresh()->preparation_status->value)->toBe('needs_review')
        ->and($preparation->fresh()->ready_at)->toBeNull()
        ->and($preparation->fresh()->getAttribute('verification_checkpoint'))->toBe($checkpoint);
})->with([true, false]);

test('stale handoff candidates are revalidated under provider and row locks', function (bool $cleanup) {
    $preparation = c6Preparation(historical: true);
    $this->mock(RequestFileSearchPreparation::class)->shouldNotReceive('handle');
    $interleaved = false;
    DB::listen(function ($event) use (&$interleaved, $preparation, $cleanup) {
        if (! $interleaved && str_contains($event->sql, 'order by next_action_at ASC NULLS LAST')) {
            $interleaved = true;
            if ($cleanup) {
                $preparation->fresh()->forceFill(['cleanup_status' => 'pending'])->save();
            } else {
                $preparation->documents()->firstOrFail()->forceFill(['status' => 'needs_review', 'error_code' => 'synthetic_incident'])->save();
            }
        }
    });
    expect(app(RecoverFileSearchDispatches::class)->handle())->toBe(0)
        ->and($interleaved)->toBeTrue()
        ->and($preparation->fresh()->getAttribute('verification_checkpoint'))->toBeNull();
    Http::assertNothingSent();
})->with([true, false]);

test('final activation dispatches C6 only after commit and physical unlock without synchronous recursion', function () {
    $dispatcher = Bus::getFacadeRoot();
    $dispatches = 0;
    RunFileSearch::updated(function ($preparation) use ($dispatcher, &$dispatches) {
        if ($preparation->wasChanged('verification_checkpoint') && $preparation->getAttribute('verification_checkpoint')['phase'] === 'store') {
            Bus::shouldReceive('dispatch')->once()->andReturnUsing(function ($job) use ($preparation, $dispatcher, &$dispatches) {
                $dispatches++;
                expect(DB::transactionLevel())->toBe(0)
                    ->and($preparation->fresh()->getAttribute('verification_checkpoint')['phase'])->toBe('store');
                $lease = app(FileSearchProviderLock::class)->acquire($preparation->getAttribute('provider_project_key'));
                $lease->release();
                $before = Http::recorded()->count();
                $job->handle(app(LocalPreparationWork::class));
                expect(Http::recorded()->count())->toBe($before);
                Bus::swap($dispatcher);

                return null;
            });
        }
    });
    try {
        $preparation = c6Preparation();
    } finally {
        Event::forget('eloquent.updated: '.RunFileSearch::class);
    }
    expect($dispatches)->toBe(1)->and($preparation->getAttribute('verification_checkpoint')['phase'])->toBe('store');
});

test('a lost commit acknowledgement rereads the canonical final result without advancing twice', function () {
    $preparation = c6Preparation();
    c6Fake($preparation);
    c6Step($preparation);
    FileSearchOperation::created(function ($operation) {
        if ($operation->kind->value === 'list_documents' && $operation->state->value === 'confirmed') {
            DB::afterCommit(fn () => throw new RuntimeException('synthetic commit acknowledgement lost'));
        }
    });
    try {
        c6Step($preparation);
    } finally {
        Event::forget('eloquent.created: '.FileSearchOperation::class);
    }
    c6Job($preparation);
    expect($preparation->fresh()->preparation_status->value)->toBe('ready')
        ->and($preparation->fresh()->getAttribute('verification_checkpoint')['page_count'])->toBe(1)
        ->and($preparation->operations()->where('kind', 'list_documents')->where('state', 'confirmed')->count())->toBe(1);
    Http::assertSentCount(2);
});
