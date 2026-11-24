<?php

use App\Actions\CreateAnalysisRun;
use App\Actions\RecoverFileSearchDispatches;
use App\Actions\RequestFileSearchPreparation;
use App\Jobs\AdvanceFileSearchPreparation;
use App\Models\FileSearchOperation;
use App\Models\RunFileSearch;
use App\Models\User;
use App\Services\Analysis\AnalysisConfiguration;
use App\Services\FileSearch\FileSearchAdmission;
use App\Services\FileSearch\FileSearchCoordinationException;
use App\Services\FileSearch\FileSearchDocumentClock;
use App\Services\FileSearch\FileSearchProviderLock;
use App\Services\FileSearch\LocalPreparationWork;
use App\Services\FileSearch\OperationalPolicy;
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
    config(['file_search.simulate_store_creation' => true, 'file_search.simulate_document_preparation' => true,
        'file_search.simulate_inventory_verification' => true, 'file_search.simulate_cleanup' => true,
        'file_search.allow_real' => true, 'file_search.api_key' => 'synthetic-d-secret',
        'file_search.provider_project_key' => 'projects/123456789012',
        'file_search.operational_policy' => OperationalPolicy::inventorySimulation()]);
});

afterEach(fn () => Date::setTestNow(null));

function dDue(RunFileSearch $preparation): void
{
    $clock = app(FileSearchDocumentClock::class);
    $next = $preparation->fresh()->getAttribute('next_action_at');
    $rate = $preparation->fresh()->providerControl->getAttribute('next_request_at');
    foreach ([$next, $rate] as $instant) {
        if ($instant !== null) {
            $clock->elapsed += max(0, $clock->now()->diffInSeconds($instant, false));
        }
    }
}

/** Build ready through the real C3/C4/C6 coordinator, never fabricated ready rows. */
function dReady(): RunFileSearch
{
    $project = AnalysisRunFixtures::project();
    $configuration = AnalysisConfiguration::documentSimulation();
    $configuration['indexing_enabled'] = true;
    $run = app(CreateAnalysisRun::class)->handle($project->user, $project, AnalysisRunFixtures::ids($project), (string) Str::uuid(), $configuration);
    $preparation = app(RequestFileSearchPreparation::class)->handle($project->user, $run);
    app()->instance(FileSearchDocumentClock::class, new InventorySimulationClock(CarbonImmutable::parse(DB::selectOne('select clock_timestamp() as instant')->instant)));
    Http::fake(function ($request) use ($preparation) {
        expect(DB::transactionLevel())->toBe(0);
        $kind = $request->hasHeader('X-Goog-Upload-Protocol') ? 'start_upload'
            : ($request->method() === 'POST' ? ($preparation->fresh()->remote_store_name === null ? 'create_store' : 'finish_upload')
                : (str_contains($request->url(), '/operations/') ? 'get_operation'
                    : (str_contains($request->url(), '/documents?') ? 'list_documents'
                        : (str_contains($request->url(), '/documents/') ? 'get_document' : 'get_store'))));
        $intent = $preparation->operations()->whereNull('intent_id')->where('kind', $kind)->reorder()->latest('id')->firstOrFail();
        $store = 'fileSearchStores/synthetic-d';
        $id = $intent->run_document_id;

        return match ($kind) {
            'create_store', 'get_store' => Http::response(['name' => $store]),
            'start_upload' => Http::response('', 200, ['X-Goog-Upload-URL' => 'https://generativelanguage.googleapis.com/upload/v1beta/'.$store.':uploadToFileSearchStore?upload_id=doc-'.$id]),
            'finish_upload' => Http::response(['name' => $store.'/upload/operations/op-'.$id], 200, ['X-Goog-Upload-Status' => 'final']),
            'get_operation' => Http::response(['name' => $store.'/upload/operations/op-'.$id, 'done' => true, 'response' => ['documentName' => $store.'/documents/doc-'.$id]]),
            'get_document' => Http::response(['name' => $store.'/documents/doc-'.$id, 'state' => 'STATE_ACTIVE']),
            'list_documents' => Http::response(['documents' => $preparation->documents()->get()->map(fn ($d) => ['name' => $d->getAttribute('remote_document_name'), 'state' => 'STATE_ACTIVE'])->all()]),
        };
    });
    for ($i = 0; $i < 18; $i++) {
        dDue($preparation);
        (new AdvanceFileSearchPreparation($run->id))->handle(app(LocalPreparationWork::class));
    }
    expect($preparation->fresh()->preparation_status->value.' '.($preparation->fresh()->getAttribute('error_code') ?? ''))
        ->toBe('ready ');
    Http::swap(new Factory);
    Http::preventStrayRequests();

    return $preparation->fresh();
}

/** A provider double: force=true removes only the exact document and its chunks. */
function dProvider(RunFileSearch $preparation, ?Closure $override = null): void
{
    $documents = array_fill_keys($preparation->documents()->pluck('remote_document_name')->all(), true);
    $storePresent = true;
    Http::fake(function ($request, $options) use ($preparation, $override, &$documents, &$storePresent) {
        expect(DB::transactionLevel())->toBe(0)->and($options['timeout'])->toBe(15);
        $intent = $preparation->operations()->whereNull('intent_id')->reorder()->latest('id')->firstOrFail();
        expect($intent->observations()->latest('id')->first()->state->value)->toBe('dispatched');
        $kind = $intent->kind->value;
        $resource = $intent->getAttribute('remote_resource_name');
        if ($override !== null) {
            $custom = $override($request, $kind, $resource, $documents, $storePresent);
            if ($custom !== null) {
                return $custom;
            }
        }
        $missing = fn () => Http::response(['error' => ['status' => 'NOT_FOUND']], 404);
        if ($kind === 'get_store') {
            return $storePresent ? Http::response(['name' => $resource]) : $missing();
        }
        if ($kind === 'get_document') {
            return isset($documents[$resource]) ? Http::response(['name' => $resource, 'state' => 'STATE_ACTIVE']) : $missing();
        }
        if ($kind === 'list_documents') {
            return Http::response(['documents' => array_map(fn ($name) => ['name' => $name, 'state' => 'STATE_ACTIVE'], array_keys($documents))]);
        }
        if ($kind === 'delete_document') {
            expect($request['force'])->toBe('true');
            unset($documents[$resource]);

            return Http::response('{}');
        }
        expect($kind)->toBe('delete_store')->and($request['force'])->toBe('false');
        if ($documents !== []) {
            return Http::response(['error' => ['status' => 'FAILED_PRECONDITION']], 400);
        }
        $storePresent = false;

        return Http::response('{}');
    });
}

function dStep(RunFileSearch $preparation, bool $resume = true, bool $consent = true): string
{
    dDue($preparation);
    $before = count(Http::recorded());
    $result = app(FileSearchAdmission::class)->cleanup($preparation->run->project->user, $preparation->run_id, $resume, $consent);
    expect(count(Http::recorded()) - $before)->toBeLessThanOrEqual(1);

    return $result;
}

test('C3 C4 C6 ready reaches exact store absence in nineteen manual requests preserving history', function () {
    $preparation = dReady();
    $history = $preparation->operations()->get()->map->getAttributes()->all();
    $checkpoint = $preparation->getAttribute('verification_checkpoint');
    $before = $preparation->only(['ready_at', 'requested_at', 'execution_policy_snapshot', 'remote_store_name']);
    $run = $preparation->run->getAttributes();
    $originals = $preparation->run->runDocuments()->get()->map->getAttributes()->all();
    dProvider($preparation);
    for ($i = 0; $i < 19; $i++) {
        dStep($preparation, $i !== 0);
    }
    $cleaned = $preparation->fresh();
    expect($cleaned->cleanup_status->value)->toBe('completed')->and($cleaned->cleaned_at)->not->toBeNull()
        ->and($cleaned->preparation_status->value)->toBe('cancelled')
        ->and($cleaned->only(array_keys($before)))->toEqual($before)
        ->and($cleaned->run->getAttributes())->toEqual($run)
        ->and($cleaned->run->runDocuments()->get()->map->getAttributes()->all())->toEqual($originals)
        ->and($cleaned->documents()->where('status', 'deleted')->count())->toBe(5);
    $afterCheckpoint = $cleaned->getAttribute('verification_checkpoint');
    unset($afterCheckpoint['cleanup']);
    expect($afterCheckpoint)->toEqual($checkpoint);
    foreach ($history as $event) {
        expect(FileSearchOperation::findOrFail($event['id'])->getAttributes())->toEqual($event);
    }
    Http::assertSentCount(19);
    expect(dStep($preparation))->toBe('completed');
    Http::assertSentCount(19);
    expect($cleaned->operations()->whereNull('intent_id')->where('kind', 'delete_document')->count())->toBe(5)
        ->and($cleaned->operations()->where('state', 'prepared')->whereDoesntHave('observations', fn ($q) => $q->whereIn('state', ['confirmed', 'rejected']))->count())->toBe(0);
});

test('command requires actor ownership explicit resume and consent for every document delete', function () {
    $preparation = dReady();
    dProvider($preparation);
    $owner = $preparation->run->project->user_id;
    $this->artisan('file-search:cleanup', ['run' => $preparation->run_id])->assertExitCode(2);
    $this->artisan('file-search:cleanup', ['run' => $preparation->run_id, '--user' => User::factory()->create()->id])->assertFailed();
    Http::assertNothingSent();
    dDue($preparation);
    $this->artisan('file-search:cleanup', ['run' => $preparation->run_id, '--user' => $owner])->assertSuccessful();
    $this->artisan('file-search:cleanup', ['run' => $preparation->run_id, '--user' => $owner])->assertFailed();
    dStep($preparation); // document GET
    dDue($preparation);
    foreach ([[], ['--allow-document-chunks' => true], ['--allow-document-chunks' => true, '--confirm-run' => $preparation->run_id + 1]] as $flags) {
        $this->artisan('file-search:cleanup', array_merge(['run' => $preparation->run_id, '--user' => $owner, '--resume' => true], $flags))->assertFailed();
    }
    Http::assertSentCount(2);
    $this->artisan('file-search:cleanup', ['run' => $preparation->run_id, '--user' => $owner, '--resume' => true,
        '--allow-document-chunks' => true, '--confirm-run' => $preparation->run_id])->assertSuccessful();
    dStep($preparation); // absence
    dStep($preparation); // next document GET
    dStep($preparation, consent: false);
    expect($preparation->fresh()->getAttribute('error_code'))->toBe('cleanup_consent_required');
    Http::assertSentCount(5);
});

test('requesting cleanup prevents old jobs and recovery from advancing preparation', function () {
    $preparation = dReady();
    dProvider($preparation);
    dStep($preparation, false);
    $count = $preparation->operations()->count();
    (new AdvanceFileSearchPreparation($preparation->run_id))->handle(app(LocalPreparationWork::class));
    expect(app(RecoverFileSearchDispatches::class)->handle())->toBe(0)
        ->and($preparation->operations()->count())->toBe($count);
    Http::assertSentCount(1);
});

test('nonempty inventory including an unknown document blocks store deletion durably', function () {
    $preparation = dReady();
    dProvider($preparation, fn ($request, $kind) => $kind === 'list_documents'
        ? Http::response(['documents' => [['name' => $preparation->remote_store_name.'/documents/unknown', 'state' => 'STATE_ACTIVE']]]) : null);
    for ($i = 0; $i < 17; $i++) {
        dStep($preparation, $i !== 0);
    }
    expect($preparation->fresh()->getAttribute('error_code'))->toBe('cleanup_inventory_not_empty');
    expect($preparation->fresh()->getAttribute('verification_checkpoint')['cleanup']['unexpected_document_names'])
        ->toBe([$preparation->remote_store_name.'/documents/unknown'])
        ->and($preparation->fresh()->getRawOriginal('verification_checkpoint'))->not->toContain('/documents/unknown')
        ->and($preparation->fresh()->toJson())->not->toContain('/documents/unknown');
    dStep($preparation);
    expect($preparation->operations()->where('kind', 'delete_store')->exists())->toBeFalse();
    Http::assertSentCount(17);
});

test('empty pages with cursors must finish and pagination cannot cycle or exceed its bound', function (string $case) {
    $preparation = dReady();
    $page = 0;
    dProvider($preparation, function ($request, $kind) use (&$page, $case) {
        if ($kind !== 'list_documents') {
            return null;
        }
        $page++;

        return Http::response($case === 'complete' && $page === 2 ? ['documents' => []]
            : ['documents' => [], 'nextPageToken' => $case === 'cycle' ? 'same' : 'page-'.$page]);
    });
    for ($i = 0; $i < 17; $i++) {
        dStep($preparation, $i !== 0);
    }
    expect($preparation->operations()->where('kind', 'delete_store')->exists())->toBeFalse();
    if ($case === 'complete') {
        dStep($preparation);
        dStep($preparation);
        dStep($preparation);
        expect($preparation->fresh()->cleanup_status->value)->toBe('completed');
        Http::assertSentCount(20);
    } elseif ($case === 'cycle') {
        dStep($preparation);
        // The gateway rejects an immediately repeated cursor before returning a page.
        expect($preparation->fresh()->getAttribute('error_code'))->toBe('cleanup_read_invalid');
    } else {
        for ($i = 0; $i < 10; $i++) {
            dStep($preparation);
        }
        expect($preparation->fresh()->getAttribute('error_code'))->toBe('cleanup_inventory_incomplete');
    }
    if ($case !== 'complete') {
        expect($preparation->operations()->where('kind', 'delete_store')->exists())->toBeFalse();
    }
})->with(['complete', 'cycle', 'limit']);

test('an unresolved upload preserves evidence and forbids cleanup mutations', function (bool $known) {
    $preparation = dReady();
    $document = $preparation->documents()->firstOrFail();
    $intent = (new FileSearchOperation)->forceFill(['run_id' => $preparation->run_id, 'run_document_id' => $document->run_document_id,
        'event_key' => (string) Str::uuid(), 'subject_key' => 'document:'.$document->run_document_id, 'kind' => 'finish_upload',
        'state' => 'prepared', 'request_fingerprint' => hash('sha256', 'unresolved'), 'remote_store_name' => $preparation->remote_store_name]);
    $intent->save();
    DB::transaction(function () use ($intent, $known, $preparation): void {
        foreach (['dispatched', 'uncertain'] as $state) {
            (new FileSearchOperation)->forceFill(['run_id' => $intent->run_id, 'run_document_id' => $intent->run_document_id,
                'intent_id' => $intent->id, 'event_key' => (string) Str::uuid(), 'subject_key' => $intent->getAttribute('subject_key'),
                'kind' => 'finish_upload', 'state' => $state, 'error_code' => $state === 'uncertain' ? 'synthetic_lost' : null,
                'remote_store_name' => $preparation->remote_store_name,
                'remote_resource_name' => $known ? $preparation->remote_store_name.'/upload/operations/lost' : null])->save();
        }
    });
    dProvider($preparation);
    dStep($preparation, false);
    expect($preparation->fresh()->getAttribute('error_code'))->toBe('cleanup_upload_unresolved')
        ->and($intent->observations()->latest('id')->first()->state->value)->toBe('uncertain');
    Http::assertNothingSent();
})->with([true, false]);

test('lost DELETE is resolved only by exact absence and never repeated while present', function (bool $absent, bool $store) {
    $preparation = dReady();
    $lost = false;
    dProvider($preparation, function ($request, $kind, $resource, &$documents, &$storePresent) use (&$lost, $absent, $store) {
        if (! $lost && $kind === ($store ? 'delete_store' : 'delete_document')) {
            $lost = true;
            if ($absent) {
                if ($store) {
                    $storePresent = false;
                } else {
                    unset($documents[$resource]);
                }
            }
            throw new ConnectionException('synthetic lost DELETE response');
        }

        return null;
    });
    $steps = $store ? 18 : 3;
    for ($i = 0; $i < $steps; $i++) {
        dStep($preparation, $i !== 0);
    }
    $delete = $preparation->operations()->whereNull('intent_id')->where('kind', $store ? 'delete_store' : 'delete_document')->reorder()->latest('id')->firstOrFail();
    expect($delete->observations()->latest('id')->first()->state->value)->toBe('uncertain');
    dStep($preparation);
    expect($delete->observations()->latest('id')->first()->state->value)->toBe($absent ? 'confirmed' : 'uncertain');
    if (! $absent) {
        dStep($preparation);
        expect($preparation->fresh()->cleanup_status->value)->toBe('needs_review')
            ->and($preparation->fresh()->getAttribute('error_code'))->toBe('cleanup_resource_present');
    }
    expect($preparation->operations()->whereNull('intent_id')->where('kind', $store ? 'delete_store' : 'delete_document')->count())->toBe(1);
})->with([true, false])->with([true, false]);

test('cleanup spends reserve after ordinary capacity and preparation deadline are exhausted', function () {
    $preparation = dReady();
    app(FileSearchDocumentClock::class)->elapsed += 3601;
    // Old confirmed work has left the shared window; unresolved roots do not age out.
    for ($i = 0; $i < 86; $i++) {
        (new FileSearchOperation)->forceFill(['run_id' => $preparation->run_id, 'event_key' => (string) Str::uuid(), 'subject_key' => 'store',
            'kind' => 'get_store', 'state' => 'prepared', 'request_fingerprint' => hash('sha256', 'ordinary-'.$i)])->save();
    }
    dProvider($preparation);
    for ($i = 0; $i < 19; $i++) {
        dStep($preparation, $i !== 0);
    }
    expect($preparation->fresh()->cleanup_status->value)->toBe('completed');
    Http::assertSentCount(19);
});

test('shared saturation preserves cursor for a later explicit resume', function () {
    $preparation = dReady();
    $used = $preparation->operations()->whereNull('intent_id')->count();
    for ($i = $used; $i < 106; $i++) {
        (new FileSearchOperation)->forceFill(['run_id' => $preparation->run_id, 'event_key' => (string) Str::uuid(), 'subject_key' => 'store',
            'kind' => 'get_store', 'state' => 'prepared', 'request_fingerprint' => hash('sha256', 'shared-'.$i)])->save();
    }
    dProvider($preparation);
    dStep($preparation, false);
    Http::assertNothingSent();
    $checkpoint = $preparation->fresh()->getAttribute('verification_checkpoint')['cleanup'];
    expect($checkpoint['phase'])->toBe('store')->and($preparation->fresh()->getAttribute('next_action_at'))->not->toBeNull();
    // Even old unresolved reservations keep capacity. Closing one unsent root releases exactly one unit.
    $root = $preparation->operations()->whereNull('intent_id')->whereDoesntHave('observations')->firstOrFail();
    DB::transaction(fn () => (new FileSearchOperation)->forceFill(['run_id' => $root->run_id, 'intent_id' => $root->id, 'event_key' => (string) Str::uuid(),
        'subject_key' => 'store', 'kind' => 'get_store', 'state' => 'rejected', 'error_code' => 'synthetic_not_sent'])->save());
    dStep($preparation);
    Http::assertSentCount(1);
});

test('shared saturation after store DELETE preserves absence confirmation until explicit resume', function () {
    $preparation = dReady();
    dProvider($preparation);
    for ($i = 0; $i < 18; $i++) {
        dStep($preparation, $i !== 0);
    }
    Http::assertSentCount(18);
    $checkpoint = $preparation->fresh()->getAttribute('verification_checkpoint');
    $delete = $preparation->operations()->whereNull('intent_id')->where('kind', 'delete_store')->sole();
    expect($checkpoint['cleanup']['phase'])->toBe('store_absence')
        ->and($checkpoint['cleanup']['pending_delete_intent_id'])->toBe($delete->id)
        ->and($delete->observations()->latest('id')->first()->state->value)->toBe('awaiting_remote');

    $limit = $preparation->execution_policy_snapshot['max_requests_per_window'];
    $used = $preparation->operations()->whereNull('intent_id')->count();
    for ($i = $used; $i < $limit; $i++) {
        (new FileSearchOperation)->forceFill(['run_id' => $preparation->run_id, 'event_key' => (string) Str::uuid(), 'subject_key' => 'store',
            'kind' => 'get_store', 'state' => 'prepared', 'request_fingerprint' => hash('sha256', 'store-absence-shared-'.$i)])->save();
    }
    expect(dStep($preparation))->toBe('running');
    Http::assertSentCount(18);
    $blocked = $preparation->fresh();
    expect($blocked->getAttribute('verification_checkpoint'))->toBe($checkpoint)
        ->and($blocked->cleanup_status->value)->toBe('running')
        ->and($blocked->cleaned_at)->toBeNull()
        ->and($blocked->getAttribute('next_action_at'))->not->toBeNull()
        ->and($preparation->operations()->whereNull('intent_id')->count())->toBe($limit)
        ->and($delete->observations()->latest('id')->first()->state->value)->toBe('awaiting_remote');

    // Release an unsent reservation; the existing clock observes the persisted retry time.
    $root = $preparation->operations()->whereNull('intent_id')->whereDoesntHave('observations')->firstOrFail();
    DB::transaction(fn () => (new FileSearchOperation)->forceFill(['run_id' => $root->run_id, 'intent_id' => $root->id, 'event_key' => (string) Str::uuid(),
        'subject_key' => 'store', 'kind' => 'get_store', 'state' => 'rejected', 'error_code' => 'synthetic_not_sent'])->save());
    expect(dStep($preparation))->toBe('completed');
    Http::assertSentCount(19);
    [$request, $response] = Http::recorded()->last();
    $storeUrl = 'https://generativelanguage.googleapis.com/v1beta/'.$preparation->remote_store_name;
    expect($request->method())->toBe('GET')->and($request->url())->toBe($storeUrl)
        ->and($response->status())->toBe(404)->and($response->json('error.status'))->toBe('NOT_FOUND');
    $completed = $preparation->fresh();
    expect($completed->cleanup_status->value)->toBe('completed')->and($completed->cleaned_at)->not->toBeNull()
        ->and($completed->getAttribute('verification_checkpoint')['cleanup']['phase'])->toBe('completed')
        ->and($completed->getAttribute('verification_checkpoint')['cleanup']['pending_delete_intent_id'])->toBeNull()
        ->and($preparation->operations()->whereNull('intent_id')->where('kind', 'delete_store')->count())->toBe(1)
        ->and($delete->observations()->where('state', 'dispatched')->count())->toBe(1)
        ->and(Http::recorded(fn ($request) => $request->method() === 'DELETE' && $request->url() === $storeUrl.'?force=false')->count())->toBe(1);
});

test('authentication and quota pauses prevent diagnostic GET for uncertain DELETE', function (string $pause) {
    $preparation = dReady();
    dProvider($preparation, function ($request, $kind) {
        if ($kind === 'delete_document') {
            throw new ConnectionException('synthetic lost response');
        }

        return null;
    });
    for ($i = 0; $i < 3; $i++) {
        dStep($preparation, $i !== 0);
    }
    $preparation->providerControl->forceFill(['pause_code' => $pause, 'paused_until' => null])->save();
    dStep($preparation);
    expect($preparation->fresh()->getAttribute('error_code'))->toBe('cleanup_provider_paused');
    Http::assertSentCount(2); // lost response is not in Laravel's recorded response pairs
})->with(['provider_authentication', 'provider_quota']);

test('simulation opt in and concrete HTTP allow lists cannot authorize real cleanup', function (string $case) {
    $preparation = dReady();
    $owner = $preparation->run->project->user;
    if ($case === 'off') {
        config(['file_search.simulate_cleanup' => false]);
    } elseif ($case === 'environment') {
        app()->instance('env', 'production');
    } else {
        Http::allowStrayRequests(['https://generativelanguage.googleapis.com/v1beta/fileSearchStores*']);
    }
    try {
        expect(fn () => app(FileSearchAdmission::class)->cleanup($owner, $preparation->run_id))->toThrow(FileSearchCoordinationException::class);
    } finally {
        app()->instance('env', 'testing');
    }
    Http::assertNothingSent();
    expect($preparation->fresh()->cleanup_status->value)->toBe('not_requested');
})->with(['off', 'environment', 'allowlist']);

test('foreign provider configuration or missing document provenance stops without deleting', function (bool $provider) {
    $preparation = dReady();
    dProvider($preparation);
    if ($provider) {
        config(['file_search.provider_project_key' => 'projects/987654321']);
        expect(fn () => dStep($preparation, false))->toThrow(FileSearchCoordinationException::class);
    } else {
        $document = $preparation->documents()->firstOrFail();
        DB::table('run_file_search_documents')->where('run_document_id', $document->run_document_id)
            ->update(['remote_document_name' => $preparation->remote_store_name.'/documents/unproven']);
        dStep($preparation, false);
        expect($preparation->fresh()->getAttribute('error_code'))->toBe('cleanup_document_unconfirmed');
    }
    Http::assertNothingSent();
})->with([true, false]);

test('physical provider exclusion prevents a simultaneous cleanup invocation', function () {
    $preparation = dReady();
    dProvider($preparation);
    $lease = app(FileSearchProviderLock::class)->acquire($preparation->getAttribute('provider_project_key'));
    try {
        expect(fn () => dStep($preparation, false))->toThrow(FileSearchCoordinationException::class);
    } finally {
        $lease->release();
    }
    Http::assertNothingSent();
    expect($preparation->fresh()->cleanup_status->value)->toBe('not_requested');
});

test('rolled back barrier sends nothing and reuses prepared delete only with renewed consent', function () {
    $preparation = dReady();
    dProvider($preparation);
    dStep($preparation, false);
    dStep($preparation);
    $fail = true;
    Event::listen('eloquent.creating: '.FileSearchOperation::class, function ($event) use (&$fail): void {
        if ($fail && $event->kind->value === 'delete_document' && $event->state->value === 'dispatched') {
            throw new RuntimeException('synthetic barrier rollback');
        }
    });
    dStep($preparation);
    $root = $preparation->operations()->whereNull('intent_id')->where('kind', 'delete_document')->firstOrFail();
    expect($root->observations()->exists())->toBeFalse();
    Http::assertSentCount(2);
    $fail = false;
    dStep($preparation, consent: false);
    Http::assertSentCount(2);
    dStep($preparation);
    expect($preparation->operations()->whereNull('intent_id')->where('kind', 'delete_document')->count())->toBe(1)
        ->and($root->observations()->latest('id')->first()->state->value)->toBe('awaiting_remote');
    Http::assertSentCount(3);
});

test('failed result and quarantine persistence retain a permit until explicit expired recovery without repeating DELETE', function () {
    $preparation = dReady();
    dProvider($preparation);
    dStep($preparation, false);
    dStep($preparation);
    $fail = true;
    Event::listen('eloquent.creating: '.FileSearchOperation::class, function ($event) use (&$fail): void {
        if ($fail && $event->kind->value === 'delete_document' && in_array($event->state->value, ['awaiting_remote', 'uncertain'], true)) {
            throw new RuntimeException('synthetic persistence loss');
        }
    });
    dStep($preparation);
    $root = $preparation->operations()->whereNull('intent_id')->where('kind', 'delete_document')->firstOrFail();
    expect($root->observations()->latest('id')->first()->state->value)->toBe('dispatched')
        ->and($preparation->fresh()->getAttribute('lease_token'))->not->toBeNull();
    $fail = false;
    dStep($preparation);
    Http::assertSentCount(3);
    app(FileSearchDocumentClock::class)->elapsed += 76;
    dStep($preparation);
    expect($root->observations()->latest('id')->first()->state->value)->toBe('confirmed')
        ->and($preparation->documents()->where('status', 'deleted')->count())->toBe(1)
        ->and($preparation->operations()->whereNull('intent_id')->where('kind', 'delete_document')->count())->toBe(1)
        ->and($preparation->fresh()->getAttribute('lease_token'))->toBeNull();
    Http::assertSentCount(4);
});

test('an invalid absence response cannot mark a document deleted', function (string $case) {
    $preparation = dReady();
    $deleted = false;
    dProvider($preparation, function ($request, $kind) use ($case, &$deleted) {
        if ($kind === 'delete_document') {
            $deleted = true;
        }
        if ($kind === 'get_document' && $deleted) {
            return match ($case) {
                'unclassified404' => Http::response([], 404),
                'authentication' => Http::response(['error' => ['status' => 'PERMISSION_DENIED']], 403),
                'different_identity' => Http::response(['name' => 'fileSearchStores/synthetic-d/documents/other', 'state' => 'STATE_ACTIVE']),
            };
        }

        return null;
    });
    for ($i = 0; $i < 4; $i++) {
        dStep($preparation, $i !== 0);
    }
    expect($preparation->documents()->where('status', 'deleted')->count())->toBe(0)
        ->and($preparation->operations()->where('kind', 'delete_store')->exists())->toBeFalse();
})->with(['unclassified404', 'authentication', 'different_identity']);
