<?php

use App\Actions\CreateAnalysisRun;
use App\Actions\RecoverFileSearchDispatches;
use App\Actions\RequestFileSearchPreparation;
use App\Jobs\AdvanceFileSearchPreparation;
use App\Models\AnalysisRun;
use App\Models\FileSearchOperation;
use App\Models\FileSearchProviderControl;
use App\Models\RunFileSearch;
use App\Services\FileSearch\FileSearchAdmission;
use App\Services\FileSearch\FileSearchCoordinationException;
use App\Services\FileSearch\FileSearchDocumentClock;
use App\Services\FileSearch\FileSearchException;
use App\Services\FileSearch\FileSearchFailure;
use App\Services\FileSearch\FileSearchGateway;
use App\Services\FileSearch\FileSearchProviderLock;
use App\Services\FileSearch\FileSearchTrial;
use App\Services\FileSearch\FileSearchTrialAuthorization;
use App\Services\FileSearch\FileSearchTrialEvidence;
use App\Services\FileSearch\FileSearchTrialWorker;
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
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\AnalysisRunFixtures;
use Tests\Support\FileSearchSignedFixture;
use Tests\Support\InventorySimulationClock;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(DatabaseMigrations::class);

beforeEach(function () {
    Storage::fake('documents', ['throw' => true]);
    Storage::fake('local', ['throw' => true]);
    Bus::fake();
    Http::swap(new Factory);
    Http::preventStrayRequests();
    config(['file_search.simulate_trial' => true, 'file_search.simulate_store_creation' => true,
        'file_search.simulate_document_preparation' => true, 'file_search.simulate_inventory_verification' => true,
        'file_search.simulate_cleanup' => true, 'file_search.allow_real' => true,
        'file_search.api_key' => 'synthetic-trial-key', 'file_search.provider_project_key' => 'projects/123456789012',
        'file_search.operational_policy' => FileSearchTrial::policy()]);
    app()->instance(FileSearchDocumentClock::class, new InventorySimulationClock(CarbonImmutable::parse(DB::selectOne('select clock_timestamp() as instant')->instant)));
    app(FileSearchDocumentClock::class)->now();
});

afterEach(function () {
    Date::setTestNow(null);
    Carbon::setTestNow(null);
});

/** @return array{AnalysisRun, array<string, mixed>} */
function trialInput(): array
{
    $project = AnalysisRunFixtures::project();
    $run = app(CreateAnalysisRun::class)->handle($project->user, $project, AnalysisRunFixtures::ids($project), (string) Str::uuid(), FileSearchTrial::configuration());
    $issued = app(FileSearchDocumentClock::class)->now()->utc()->subSecond();
    $manifest = ['simulation_only' => true, 'run_id' => $run->id, 'project_id' => $project->id,
        'owner_id' => $project->user_id, 'operator' => 'synthetic-operator',
        'provider_project_key' => 'projects/123456789012', 'input_fingerprint' => $run->input_fingerprint,
        'profile' => $run->configuration_snapshot['indexing_profile'], 'policy' => FileSearchTrial::policy(),
        'documents' => $run->runDocuments()->orderBy('position')->get()->map(fn ($d) => $d->only(['id', 'document_id', 'position', 'size_snapshot', 'sha256_snapshot']))->all(),
        'issued_at' => $issued->format('Y-m-d\TH:i:s.u\Z'), 'expires_at' => $issued->addSeconds(10800)->format('Y-m-d\TH:i:s.u\Z')];

    return [$run, $manifest];
}

function trialPreparation(): RunFileSearch
{
    [$run, $manifest] = trialInput();
    app(FileSearchTrial::class)->installSimulation($manifest, 'synthetic-operator');

    return app(RequestFileSearchPreparation::class)->handle($run->project->user, $run);
}

function trialDue(RunFileSearch $preparation): void
{
    $clock = app(FileSearchDocumentClock::class);
    foreach ([$preparation->fresh()->getAttribute('next_action_at'), $preparation->fresh()->providerControl->getAttribute('next_request_at')] as $instant) {
        if ($instant !== null) {
            $clock->elapsed += max(0, $clock->now()->diffInSeconds($instant, false));
        }
    }
}

/** Single provider for the existing C3/C4/C6/D flow; supports simulated latency/faults. */
function trialProvider(RunFileSearch $preparation, ?Closure $override = null): void
{
    $documents = [];
    $present = false;
    $end = null;
    Http::fake(function ($request) use ($preparation, $override, &$documents, &$present, &$end) {
        expect(DB::transactionLevel())->toBe(0);
        $clock = app(FileSearchDocumentClock::class);
        if ($end !== null) {
            expect($clock->seconds() - $end)->toBeGreaterThanOrEqual(20);
        }
        $intent = $preparation->fresh()->providerControl->busyIntent;
        expect($intent->observations()->latest('id')->first()->state->value)->toBe('dispatched');
        $kind = $intent->kind->value;
        $store = 'fileSearchStores/synthetic-trial';
        $id = $intent->run_document_id;
        $resource = $intent->getAttribute('remote_resource_name');
        try {
            if ($override !== null && ($custom = $override($request, $intent, $documents, $present)) !== null) {
                return $custom;
            }
            switch ($kind) {
                case 'create_store':
                    $present = true;

                    return Http::response(['name' => $store]);
                case 'start_upload':
                    return Http::response('', 200, ['X-Goog-Upload-URL' => 'https://generativelanguage.googleapis.com/upload/v1beta/'.$store.':uploadToFileSearchStore?upload_id=doc-'.$id]);
                case 'finish_upload':
                    $documents[$store.'/documents/doc-'.$id] = true;

                    return Http::response(['name' => $store.'/upload/operations/op-'.$id, 'done' => true,
                        'response' => ['documentName' => $store.'/documents/doc-'.$id]], 200, ['X-Goog-Upload-Status' => 'final']);
                case 'get_document':
                    return isset($documents[$resource]) ? Http::response(['name' => $resource, 'state' => 'STATE_ACTIVE']) : Http::response(['error' => ['status' => 'NOT_FOUND']], 404);
                case 'get_store':
                    return $present ? Http::response(['name' => $store]) : Http::response(['error' => ['status' => 'NOT_FOUND']], 404);
                case 'list_documents':
                    return Http::response(['documents' => array_map(fn ($name) => ['name' => $name, 'state' => 'STATE_ACTIVE'], array_keys($documents))]);
                case 'delete_document':
                    expect($request['force'])->toBe('true');
                    unset($documents[$resource]);

                    return Http::response('{}');
                case 'delete_store':
                    expect($documents)->toBe([])->and($request['force'])->toBe('false');
                    $present = false;

                    return Http::response('{}');
            }
            throw new RuntimeException('Unexpected simulated request.');
        } finally {
            $end = $clock->seconds();
        }
    });
}

function trialReady(RunFileSearch $preparation): void
{
    for ($i = 0; $i < 13; $i++) {
        trialDue($preparation);
        (new AdvanceFileSearchPreparation($preparation->run_id))->handle(app(LocalPreparationWork::class));
    }
    expect($preparation->fresh()->preparation_status->value)->toBe('ready');
}

function trialCleanup(RunFileSearch $preparation, bool $resume = true, bool $consent = true): string
{
    trialDue($preparation);
    $before = count(Http::recorded());
    $result = app(FileSearchAdmission::class)->cleanup($preparation->run->project->user, $preparation->run_id, $resume, $consent);
    expect(count(Http::recorded()) - $before)->toBeLessThanOrEqual(1);

    return $result;
}

/** Offline fictitious approval fixture. No production purpose, key, path or issuer.
 * @param  array<string, mixed>  $manifest
 * @return array{FileSearchTrialAuthorization, string, string, string}
 */
function signedTrialFixture(array $manifest): array
{
    return FileSearchSignedFixture::issue($manifest);
}

test('signed trial runs C3 C4 C6 and D with linked private cuts and unchanged scientific state', function () {
    [$run, $manifest] = trialInput();
    [$authorization] = signedTrialFixture($manifest);
    $original = $run->fresh()->getAttributes();
    app(FileSearchTrialWorker::class)->within($authorization, 'synthetic-operator', function () use ($run, $original) {
        $p = app(RequestFileSearchPreparation::class)->handle($run->project->user, $run);
        trialProvider($p);
        expect((new AdvanceFileSearchPreparation($run->id))->connection)->toBe('file_search_trial')
            ->and((new AdvanceFileSearchPreparation($run->id))->queue)->toBe('file-search-trial-'.$run->id)
            ->and((new AdvanceFileSearchPreparation($run->id))->timeout)->toBe(90);
        trialReady($p);
        $a = json_decode(Storage::disk('local')->get('private/file-search-trials/'.$run->id.'/cut-A.json'), true);
        expect($a['evidence']['bindings'])->toHaveCount(5);
        expect(app(FileSearchTrial::class)->inspect($run->id))->toBe('cleanup_only');
        $used = app(FileSearchTrial::class)->evidence($run->id)['used'];
        for ($i = 0; $i < 19; $i++) {
            trialCleanup($p, $i !== 0);
        }
        app(FileSearchTrialEvidence::class)->capture($run->id, 'B');
        $b = json_decode(Storage::disk('local')->get('private/file-search-trials/'.$run->id.'/cut-B.json'), true);
        expect($b['evidence']['previous_sha256'])->toBe($a['sha256'])
            ->and($b['evidence']['authorization_sha256'])->toBe($a['evidence']['authorization_sha256'])
            ->and($b['evidence']['cleanup_status'])->toBe('completed')
            ->and($b['evidence']['empty_inventory']['documents'])->toBe([])
            ->and($b['evidence']['empty_inventory']['observation_id'])->toBeLessThan($b['evidence']['empty_inventory']['before_delete_store_intent_id'])
            ->and($b['evidence']['phase'])->toBe('revoked')
            ->and(count(array_filter($b['evidence']['used'], fn ($v) => $v === 'cleanup')))->toBe(19)
            ->and(array_intersect_key($b['evidence']['used'], $used))->toBe($used)
            ->and($run->fresh()->getAttributes())->toEqual($original);
        $bytes = json_encode([$a, $b]);
        foreach (['synthetic-trial-key', 'upload_id', 'pageToken', 'next_page_token', 'signature', 'PRIVATE KEY'] as $secret) {
            expect($bytes)->not->toContain($secret);
        }
        foreach (['A' => $a, 'B' => $b] as $cut => $artifact) {
            file_put_contents(storage_path('framework/testing/trial-authorization-cut-'.$cut.'.json'), json_encode($artifact, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
        }
        app(FileSearchTrialEvidence::class)->capture($run->id, 'B');
    });
    Http::assertSentCount(37);
});

test('signed authorization rejects every discordant approved binding', function (string $field) {
    [$run, $manifest] = trialInput();
    match ($field) {
        'operator' => $manifest['operator'] = 'wrong',
        'owner' => $manifest['owner_id']++, 'project' => $manifest['project_id']++,
        'run' => $manifest['run_id']++, 'provider' => $manifest['provider_project_key'] = 'projects/999',
        'input' => $manifest['input_fingerprint'] = str_repeat('0', 64),
        'profile' => $manifest['profile']['limits']['request_timeout_seconds'] = 14,
        'policy' => $manifest['policy']['max_requests_per_preparation'] = 87,
        'id' => $manifest['documents'][0]['id']++, 'document_id' => $manifest['documents'][0]['document_id']++,
        'order' => $manifest['documents'][0]['position']++, 'size' => $manifest['documents'][0]['size_snapshot']++,
        'sha256' => $manifest['documents'][0]['sha256_snapshot'] = str_repeat('f', 64),
        'expiry' => $manifest['expires_at'] = CarbonImmutable::parse($manifest['expires_at'])->addSecond()->format('Y-m-d\TH:i:s.u\Z'),
    };
    [$authorization] = signedTrialFixture($manifest);
    expect(fn () => app(FileSearchTrialWorker::class)->within($authorization, 'synthetic-operator', fn () => null))->toThrow(FileSearchCoordinationException::class);
    Http::assertNothingSent();
})->with(['operator', 'owner', 'project', 'run', 'provider', 'input', 'profile', 'policy', 'id', 'document_id', 'order', 'size', 'sha256', 'expiry']);

test('signed approval rejects tampering substitution wrong authority and simulation artifacts', function (string $fault) {
    [, $manifest] = trialInput();
    [$authorization, $prefix, $public, $hash] = signedTrialFixture($manifest);
    if ($fault === 'authority') {
        [, , $public] = signedTrialFixture($manifest);
    } else {
        $envelope = json_decode(file_get_contents($prefix.'.json'), true);
        match ($fault) {
            'tamper' => $envelope['manifest']['owner_id']++,
            'substitute' => $envelope['manifest']['operator'] = 'substitute',
            'simulation' => $envelope['manifest']['simulation_only'] = true,
            'purpose' => $envelope['purpose'] = 'file-search-live-v1',
        };
        $bytes = json_encode($envelope);
        file_put_contents($prefix.'.json', $bytes);
        if ($fault !== 'substitute') {
            $hash = hash('sha256', $bytes); // Even an attacker-provided hash cannot replace a valid signature.
        }
    }
    $authorization = FileSearchTrialAuthorization::forTesting($prefix.'.json', $public, $hash, $prefix.'.jsonl');
    expect(fn () => $authorization->manifest())->toThrow(FileSearchCoordinationException::class);
    Http::assertNothingSent();
})->with(['tamper', 'substitute', 'authority', 'simulation', 'purpose']);

test('signed worker rejects other runs direct gateway unscoped jobs recovery and loaded revocation', function () {
    [$run, $manifest] = trialInput();
    [$authorization] = signedTrialFixture($manifest);
    app(FileSearchTrialWorker::class)->within($authorization, 'synthetic-operator', function () use ($run) {
        $p = app(RequestFileSearchPreparation::class)->handle($run->project->user, $run);
        trialProvider($p);
        $job = new AdvanceFileSearchPreparation($run->id);
        $gateway = new FileSearchGateway($run->configuration_snapshot['indexing_profile'], $run->id);
        expect(fn () => (new AdvanceFileSearchPreparation($run->id + 1))->handle(app(LocalPreparationWork::class)))->toThrow(FileSearchCoordinationException::class)
            ->and(fn () => (new FileSearchGateway)->createStore('bypass'))->toThrow(FileSearchCoordinationException::class)
            ->and(fn () => $gateway->createStore('bypass'))->toThrow(FileSearchCoordinationException::class);
        app(FileSearchTrial::class)->revoke($run->id);
        expect(fn () => $job->handle(app(LocalPreparationWork::class)))->toThrow(FileSearchCoordinationException::class)
            ->and(fn () => $gateway->createStore('bypass'))->toThrow(FileSearchCoordinationException::class)
            ->and(fn () => app(RecoverFileSearchDispatches::class)->handle())->toThrow(FileSearchCoordinationException::class)
            ->and(fn () => app(FileSearchTrial::class)->stopPreparation($run->id))->toThrow(FileSearchCoordinationException::class);
        app(FileSearchTrial::class)->revoke($run->id);
    });
    expect(fn () => (new AdvanceFileSearchPreparation($run->id))->handle(app(LocalPreparationWork::class)))->toThrow(FileSearchCoordinationException::class);
    Http::assertNothingSent();
});

test('signed reload never resets counters expiry phase or missing state', function () {
    [$run, $manifest] = trialInput();
    [$authorization, $prefix] = signedTrialFixture($manifest);
    $used = null;
    app(FileSearchTrialWorker::class)->within($authorization, 'synthetic-operator', function () use ($run, &$used) {
        $p = app(RequestFileSearchPreparation::class)->handle($run->project->user, $run);
        trialProvider($p);
        (new AdvanceFileSearchPreparation($run->id))->handle(app(LocalPreparationWork::class));
        $used = app(FileSearchTrial::class)->evidence($run->id)['used'];
    });
    app(FileSearchTrialWorker::class)->within($authorization, 'synthetic-operator', function () use ($run, $manifest, $used) {
        $state = app(FileSearchTrial::class)->evidence($run->id);
        expect($state['used'])->toBe($used)->and($state['manifest']['expires_at'])->toBe($manifest['expires_at']);
        app(FileSearchTrial::class)->revoke($run->id);
    });
    app(FileSearchTrialWorker::class)->within($authorization, 'synthetic-operator', function () use ($run) {
        expect(app(FileSearchTrial::class)->evidence($run->id)['phase'])->toBe('revoked');
    });
    expect(fn () => $authorization->state(function (array &$state) {
        $state['phase'] = 'preparation';
    }))->toThrow(FileSearchCoordinationException::class);
    unlink($prefix.'.jsonl');
    expect(fn () => app(FileSearchTrialWorker::class)->within($authorization, 'synthetic-operator', fn () => null))->toThrow(FileSearchCoordinationException::class);
    expect(file_exists($prefix.'.jsonl'))->toBeFalse();
});

test('real operational entry is locked even if configuration is enabled and fakes exist', function () {
    Http::fake();
    // beforeEach deliberately enabled the testing fake profile; that flag alone grants no real scope.
    expect(config('file_search.allow_real'))->toBeTrue();
    expect(FileSearchTrialAuthorization::LINUX_OPERATIONALLY_APPROVED)->toBeTrue()
        ->and(fn () => FileSearchTrialAuthorization::loadReal())->toThrow(FileSearchCoordinationException::class);
    $this->artisan('file-search:trial-work', ['--operator' => 'synthetic-operator'])->assertFailed();
    // Preserve the closed-transport assertion at the command's cleanup boundary.
    expect(config('file_search.allow_real'))->toBeFalse();
    Http::assertNothingSent();
});

test('signed journal rejects counter rollback terminal rollback malformed tails and budget expansion', function (string $fault) {
    [, $manifest] = trialInput();
    [$authorization, $prefix] = signedTrialFixture($manifest);
    $authorization->state(function (array &$state) {
        $state['used'][99] = 'preparation';
        $state['phase'] = 'cleanup_only';
    });
    if ($fault === 'tail') {
        file_put_contents($prefix.'.jsonl', '{', FILE_APPEND);
        expect(fn () => $authorization->state(fn (array &$state) => null))->toThrow(FileSearchCoordinationException::class);
    } else {
        expect(fn () => $authorization->state(function (array &$state) use ($fault) {
            match ($fault) {
                'counter' => $state['used'] = [],
                'phase' => $state['phase'] = 'preparation',
                'budget' => $state['used'] = array_fill(1, 87, 'preparation'),
            };
        }))->toThrow(FileSearchCoordinationException::class);
        expect($authorization->state(fn (array &$state) => $state['used']))->toBe([99 => 'preparation']);
    }
})->with(['counter', 'phase', 'budget', 'tail']);

test('signed approval cannot be reissued or extend its preparation window before the first request', function () {
    [$run, $manifest] = trialInput();
    [$authorization] = signedTrialFixture($manifest);
    app(FileSearchTrialWorker::class)->within($authorization, 'synthetic-operator', function () use ($authorization, $run, $manifest) {
        expect(fn () => app(FileSearchTrial::class)->attachAuthorization($authorization, 'synthetic-operator'))->toThrow(FileSearchCoordinationException::class)
            ->and(fn () => app(FileSearchTrial::class)->installSimulation($manifest, 'synthetic-operator'))->toThrow(FileSearchCoordinationException::class);
        app(FileSearchDocumentClock::class)->elapsed += 7200;
        expect(fn () => app(RequestFileSearchPreparation::class)->handle($run->project->user, $run))->toThrow(FileSearchCoordinationException::class, 'trial_cleanup_only')
            ->and($run->fresh()->fileSearch)->toBeNull();
        app(FileSearchDocumentClock::class)->elapsed += 3600;
        config(['file_search.api_key' => '', 'gemini.api_key' => '']);
        expect(fn () => app(FileSearchTrial::class)->inspect($run->id))->toThrow(FileSearchCoordinationException::class, 'trial_expired_needs_review');
        app(FileSearchTrial::class)->revoke($run->id);
        expect(app(FileSearchTrial::class)->evidence($run->id)['phase'])->toBe('revoked');
    });
    Http::assertNothingSent();
});

test('signed native job rejects altered timing queue or retry configuration', function (string $fault) {
    [$run, $manifest] = trialInput();
    [$authorization] = signedTrialFixture($manifest);
    app(FileSearchTrialWorker::class)->within($authorization, 'synthetic-operator', function () use ($run, $fault) {
        app(RequestFileSearchPreparation::class)->handle($run->project->user, $run);
        $job = new AdvanceFileSearchPreparation($run->id);
        match ($fault) {
            'timeout' => $job->timeout = 91, 'queue' => $job->onQueue('default'),
            'retry_after' => config(['queue.connections.file_search_trial.retry_after' => 121]),
        };
        expect(fn () => $job->handle(app(LocalPreparationWork::class)))->toThrow(FileSearchCoordinationException::class, 'trial_worker_job_profile');
    });
    Http::assertNothingSent();
})->with(['timeout', 'queue', 'retry_after']);

test('signed direct gateway requires the physical provider lock even with a valid dispatched database claim', function () {
    [$run, $manifest] = trialInput();
    [$authorization] = signedTrialFixture($manifest);
    app(FileSearchTrialWorker::class)->within($authorization, 'synthetic-operator', function () use ($run) {
        $p = app(RequestFileSearchPreparation::class)->handle($run->project->user, $run);
        $locks = app(FileSearchProviderLock::class);
        $lease = $locks->acquire('projects/123456789012');
        $admission = app(FileSearchAdmission::class);
        $claim = $admission->claim($run->project->user, $run->id, $lease);
        $admission->recordDispatchBarrier($run->project->user, $claim, $lease, authorized: true, simulation: true);
        $lease->release();
        expect(fn () => (new FileSearchGateway($run->configuration_snapshot['indexing_profile'], $run->id))->createStore('soa-'.$p->correlation_key))
            ->toThrow(FileSearchCoordinationException::class, 'physical_lock_required');
        expect(app(FileSearchTrial::class)->evidence($run->id)['used'])->toBe([]);
    });
    Http::assertNothingSent();
});

test('signed trial rechecks approved document associations after worker admission', function (string $fault) {
    [$run, $manifest] = trialInput();
    [$authorization] = signedTrialFixture($manifest);
    app(FileSearchTrialWorker::class)->within($authorization, 'synthetic-operator', function () use ($run, $fault) {
        $p = app(RequestFileSearchPreparation::class)->handle($run->project->user, $run);
        $selected = $run->runDocuments()->firstOrFail();
        $changes = match ($fault) {
            'order' => ['position' => 10], 'size' => ['size_snapshot' => $selected->size_snapshot + 1],
            'hash' => ['sha256_snapshot' => str_repeat('0', 64)],
        };
        DB::table('run_documents')->where('id', $selected->id)->update($changes);
        expect(fn () => (new AdvanceFileSearchPreparation($run->id))->handle(app(LocalPreparationWork::class)))->toThrow(FileSearchCoordinationException::class)
            ->and(fn () => (new FileSearchGateway($run->configuration_snapshot['indexing_profile'], $run->id))->createStore('bypass'))->toThrow(FileSearchCoordinationException::class);
    });
    Http::assertNothingSent();
})->with(['order', 'size', 'hash']);

test('signed revocation preserves an already dispatched result but forbids subsequent requests', function () {
    [$run, $manifest] = trialInput();
    [$authorization] = signedTrialFixture($manifest);
    app(FileSearchTrialWorker::class)->within($authorization, 'synthetic-operator', function () use ($run) {
        $p = app(RequestFileSearchPreparation::class)->handle($run->project->user, $run);
        trialProvider($p, function () use ($run) {
            app(FileSearchTrial::class)->revoke($run->id);

            return Http::response(['name' => 'fileSearchStores/already-sent']);
        });
        expect(fn () => (new AdvanceFileSearchPreparation($run->id))->handle(app(LocalPreparationWork::class)))->toThrow(FileSearchCoordinationException::class);
        expect($p->fresh()->remote_store_name)->toBe('fileSearchStores/already-sent')
            ->and($p->operations()->where('state', 'confirmed')->where('kind', 'create_store')->count())->toBe(1);
        expect(fn () => (new FileSearchGateway($run->configuration_snapshot['indexing_profile'], $run->id))->getStore('fileSearchStores/already-sent'))->toThrow(FileSearchCoordinationException::class);
    });
    Http::assertSentCount(1);
});

test('signed database continuations round upward reject early duplicates and keep the native queue isolated', function () {
    $clock = trialDatabaseClock();
    [$run, $manifest] = trialInput();
    [$authorization] = signedTrialFixture($manifest);
    app(FileSearchTrialWorker::class)->within($authorization, 'synthetic-operator', function () use ($run, $clock) {
        Bus::swap(Bus::getFacadeRoot()->dispatcher);
        $p = app(RequestFileSearchPreparation::class)->handle($run->project->user, $run);
        trialProvider($p);
        $connection = app('queue')->connection('file_search_trial');
        $queue = 'file-search-trial-'.$run->id;
        expect(app('queue')->connection('database')->pop())->toBeNull();
        $connection->pop($queue)->fire();
        for ($i = 1; $i < 13; $i++) {
            $row = DB::table('jobs')->sole();
            $exact = $p->fresh()->getAttribute('next_action_at');
            expect($row->queue)->toBe($queue)->and($row->available_at)->toBeGreaterThanOrEqual($exact->getTimestamp());
            $before = count(Http::recorded());
            $connection->push(new AdvanceFileSearchPreparation($run->id), '', $queue);
            $connection->pop($queue)->fire();
            expect(count(Http::recorded()))->toBe($before)->and(DB::table('jobs')->count())->toBe(1);
            $instant = CarbonImmutable::createFromTimestampUTC($row->available_at);
            $clock->elapsed = $clock->base->diffInSeconds($instant, false);
            $clock->now();
            $connection->pop($queue)->fire();
        }
        expect($p->fresh()->preparation_status->value)->toBe('ready')
            ->and(DB::table('jobs')->count())->toBe(0)->and(config('file_search.allow_real'))->toBeFalse();
    });
});

test('trial denies entry and direct gateway without a permission even behind HTTP fakes', function () {
    [$run] = trialInput();
    Http::fake();
    expect(fn () => app(RequestFileSearchPreparation::class)->handle($run->project->user, $run))->toThrow(FileSearchCoordinationException::class)
        ->and(fn () => (new FileSearchGateway)->createStore('anything'))->toThrow(FileSearchCoordinationException::class)
        ->and(fn () => (new FileSearchGateway($run->configuration_snapshot['indexing_profile'], $run->id))->createStore('anything'))->toThrow(FileSearchCoordinationException::class);
    Http::assertNothingSent();
});

test('trial binds operator owner run project provider fingerprint profile policy and every PDF field', function (string $field) {
    [$run, $manifest] = trialInput();
    match ($field) {
        'operator' => $manifest['operator'] = 'other-operator',
        'owner' => $manifest['owner_id']++,
        'run' => $manifest['run_id']++,
        'project' => $manifest['project_id']++,
        'provider' => $manifest['provider_project_key'] = 'projects/999',
        'input' => $manifest['input_fingerprint'] = str_repeat('0', 64),
        'profile' => $manifest['profile']['limits']['request_timeout_seconds'] = 45,
        'policy' => $manifest['policy']['max_requests_per_preparation'] = 87,
        'id' => $manifest['documents'][0]['document_id']++,
        'order' => $manifest['documents'][0]['position'] = 2,
        'size' => $manifest['documents'][0]['size_snapshot']++,
        'hash' => $manifest['documents'][0]['sha256_snapshot'] = str_repeat('0', 64),
        'lifetime' => $manifest['expires_at'] = CarbonImmutable::parse($manifest['expires_at'])->addSecond()->toIso8601String(),
    };
    Http::fake();
    expect(fn () => app(FileSearchTrial::class)->installSimulation($manifest, 'synthetic-operator'))->toThrow(FileSearchCoordinationException::class);
    Http::assertNothingSent();
})->with(['operator', 'owner', 'run', 'project', 'provider', 'input', 'profile', 'policy', 'id', 'order', 'size', 'hash', 'lifetime']);

test('trial reaches evidenced ready then exact store absence while preserving all scientific inputs', function () {
    $preparation = trialPreparation();
    $run = $preparation->run->getAttributes();
    trialProvider($preparation);
    trialReady($preparation);
    $checkpoint = $preparation->fresh()->getAttribute('verification_checkpoint');
    $events = $preparation->operations()->get()->map->getAttributes()->all();
    expect(app(FileSearchTrial::class)->inspect($preparation->run_id))->toBe('cleanup_only')
        ->and($preparation->documents()->where('provider_state', 'STATE_ACTIVE')->count())->toBe(5);
    $before = count(Http::recorded());
    for ($i = 0; $i < 19; $i++) {
        trialCleanup($preparation, $i !== 0);
    }
    expect(count(Http::recorded()) - $before)->toBe(19)
        ->and($preparation->fresh()->cleanup_status->value)->toBe('completed')
        ->and($preparation->fresh()->cleaned_at)->not->toBeNull()
        ->and($preparation->fresh()->ready_at)->not->toBeNull()
        ->and($preparation->run->fresh()->getAttributes())->toEqual($run)
        ->and($preparation->documents()->where('status', 'deleted')->count())->toBe(5);
    $after = $preparation->fresh()->getAttribute('verification_checkpoint');
    unset($after['cleanup']);
    expect($after)->toEqual($checkpoint);
    foreach ($events as $event) {
        expect(FileSearchOperation::findOrFail($event['id'])->getAttributes())->toEqual($event);
    }
    expect($preparation->operations()->where('error_code', 'cleanup_absence_confirmed')->where('http_status', 404)->count())->toBe(6);
    $count = count(Http::recorded());
    expect(fn () => app(FileSearchTrial::class)->inspect($preparation->run_id))->toThrow(FileSearchCoordinationException::class, 'trial_revoked')
        ->and(fn () => trialCleanup($preparation))->toThrow(FileSearchCoordinationException::class, 'trial_revoked')
        ->and(count(Http::recorded()))->toBe($count);
});

test('revocation is reread by an already constructed job and gateway', function () {
    $preparation = trialPreparation();
    $job = new AdvanceFileSearchPreparation($preparation->run_id);
    $gateway = new FileSearchGateway($preparation->run->configuration_snapshot['indexing_profile'], $preparation->run_id);
    $otherWorker = new FileSearchTrial;
    $path = 'testing/file-search-trials/'.$preparation->run_id.'.json';
    $manifest = json_decode(Storage::disk('local')->get($path), true)['manifest'];
    $otherWorker->attachSimulation($preparation->run_id, 'synthetic-operator', FileSearchTrial::fingerprint($manifest));
    $otherWorker->revoke($preparation->run_id);
    Http::fake();
    expect(fn () => $job->handle(app(LocalPreparationWork::class)))->toThrow(FileSearchCoordinationException::class)
        ->and(fn () => $gateway->getStore('fileSearchStores/synthetic-trial'))->toThrow(FileSearchCoordinationException::class);
    Http::assertNothingSent();
});

test('revocation between a committed barrier and HTTP prevents the send and retains evidence', function () {
    $preparation = trialPreparation();
    trialProvider($preparation);
    Event::listen('eloquent.created: '.FileSearchOperation::class, function ($event) use ($preparation) {
        if ($event->state->value === 'dispatched') {
            DB::afterCommit(fn () => app(FileSearchTrial::class)->revoke($preparation->run_id));
        }
    });
    (new AdvanceFileSearchPreparation($preparation->run_id))->handle(app(LocalPreparationWork::class));
    Http::assertNothingSent();
    expect($preparation->operations()->where('state', 'dispatched')->count())->toBe(1);
});

test('20 seconds after each response and two 15 second POSTs fit the isolated upload budget', function () {
    $preparation = trialPreparation();
    trialProvider($preparation, function ($request, $intent) {
        if (in_array($intent->kind->value, ['start_upload', 'finish_upload'], true)) {
            app(FileSearchDocumentClock::class)->elapsed += 15;
        }

        return null;
    });
    $job = new AdvanceFileSearchPreparation($preparation->run_id);
    expect($job->timeout)->toBe(90)->and($job->connection)->toBe('file_search_trial_simulation')
        ->and(config('queue.connections.file_search_trial_simulation.retry_after'))->toBe(120);
    $job->handle(app(LocalPreparationWork::class));
    trialDue($preparation);
    $start = app(FileSearchDocumentClock::class)->seconds();
    $job->handle(app(LocalPreparationWork::class));
    expect(app(FileSearchDocumentClock::class)->seconds() - $start)->toBeGreaterThanOrEqual(50)->toBeLessThan(80)
        ->and($preparation->documents()->whereNotNull('remote_document_name')->count())->toBe(1);
});

test('stopping or preparation expiry permits only cleanup without resetting the authorization', function (bool $expiry) {
    $preparation = trialPreparation();
    trialProvider($preparation);
    (new AdvanceFileSearchPreparation($preparation->run_id))->handle(app(LocalPreparationWork::class));
    if ($expiry) {
        app(FileSearchDocumentClock::class)->elapsed += 7201;
    } else {
        app(FileSearchTrial::class)->stopPreparation($preparation->run_id);
    }
    expect(fn () => (new AdvanceFileSearchPreparation($preparation->run_id))->handle(app(LocalPreparationWork::class)))->toThrow(FileSearchCoordinationException::class);
    expect(trialCleanup($preparation, false))->toBe('advanced');
})->with([true, false]);

test('total expiry leaves resources and journal open for review and cannot renew the same trial', function () {
    $preparation = trialPreparation();
    trialProvider($preparation);
    (new AdvanceFileSearchPreparation($preparation->run_id))->handle(app(LocalPreparationWork::class));
    $before = $preparation->operations()->count();
    app(FileSearchDocumentClock::class)->elapsed += 10801;
    expect(fn () => trialCleanup($preparation, false))->toThrow(FileSearchCoordinationException::class)
        ->and($preparation->fresh()->cleaned_at)->toBeNull()
        ->and($preparation->operations()->count())->toBe($before);
    Http::assertSentCount(1);
});

test('ordinary saturation and deadline do not consume the forty cleanup requests or renew on restart', function () {
    $preparation = trialPreparation();
    trialProvider($preparation);
    trialReady($preparation);
    $requested = $preparation->getAttribute('requested_at');
    $policy = $preparation->execution_policy_snapshot;
    $used = $preparation->operations()->whereNull('intent_id')->count();
    for ($i = $used; $i < 86; $i++) {
        (new FileSearchOperation)->forceFill(['run_id' => $preparation->run_id, 'event_key' => (string) Str::uuid(), 'subject_key' => 'store',
            'kind' => 'get_store', 'state' => 'prepared', 'request_fingerprint' => hash('sha256', 'reserved-'.$i)])->save();
    }
    app(FileSearchDocumentClock::class)->elapsed += 7201;
    $path = 'testing/file-search-trials/'.$preparation->run_id.'.json';
    $manifest = json_decode(Storage::disk('local')->get($path), true)['manifest'];
    $worker = new FileSearchTrial;
    $worker->attachSimulation($preparation->run_id, 'synthetic-operator', FileSearchTrial::fingerprint($manifest));
    app()->instance(FileSearchTrial::class, $worker);
    expect(fn () => (new AdvanceFileSearchPreparation($preparation->run_id))->handle(app(LocalPreparationWork::class)))->toThrow(FileSearchCoordinationException::class)
        ->and(fn () => (new FileSearchTrial)->installSimulation($manifest, 'synthetic-operator'))->toThrow(FileSearchCoordinationException::class);
    $before = count(Http::recorded());
    for ($i = 0; $i < 19; $i++) {
        trialCleanup($preparation, $i !== 0);
    }
    expect(count(Http::recorded()) - $before)->toBe(19)
        ->and($preparation->fresh()->cleanup_status->value)->toBe('completed')
        ->and($preparation->fresh()->getAttribute('requested_at')->equalTo($requested))->toBeTrue()
        ->and($preparation->fresh()->execution_policy_snapshot)->toEqual($policy);
});

test('ordinary reservation exhaustion stops preparation and keeps cleanup available before the deadline', function () {
    $preparation = trialPreparation();
    trialProvider($preparation);
    (new AdvanceFileSearchPreparation($preparation->run_id))->handle(app(LocalPreparationWork::class));
    for ($i = 1; $i < 86; $i++) {
        (new FileSearchOperation)->forceFill(['run_id' => $preparation->run_id, 'event_key' => (string) Str::uuid(), 'subject_key' => 'store',
            'kind' => 'get_store', 'state' => 'prepared', 'request_fingerprint' => hash('sha256', 'reserved-'.$i)])->save();
    }
    trialDue($preparation);
    expect(fn () => (new AdvanceFileSearchPreparation($preparation->run_id))->handle(app(LocalPreparationWork::class)))->toThrow(FileSearchCoordinationException::class)
        ->and(app(FileSearchTrial::class)->inspect($preparation->run_id))->toBe('cleanup_only');
    Http::assertSentCount(1);
    expect(trialCleanup($preparation, false))->toBe('advanced');
});

test('trial recovery remains limited to its run and accepts the longer frozen policy', function () {
    $preparation = trialPreparation();
    trialProvider($preparation);
    (new AdvanceFileSearchPreparation($preparation->run_id))->handle(app(LocalPreparationWork::class));
    // Reproduce loss of C3 -> C4 dispatch without rewriting any frozen identity.
    $preparation->fresh()->forceFill(['next_action_at' => null])->save();
    expect(app(RecoverFileSearchDispatches::class)->handle())->toBe(1);
    trialDue($preparation);
    (new AdvanceFileSearchPreparation($preparation->run_id))->handle(app(LocalPreparationWork::class));
    expect($preparation->documents()->whereNotNull('remote_document_name')->count())->toBe(1);
});

test('uncertain uploads retain their barrier and forbid both resubmission and cleanup', function () {
    $preparation = trialPreparation();
    trialProvider($preparation, function ($request, $intent) {
        if ($intent->kind->value === 'finish_upload') {
            throw new ConnectionException('synthetic lost upload response');
        }

        return null;
    });
    (new AdvanceFileSearchPreparation($preparation->run_id))->handle(app(LocalPreparationWork::class));
    trialDue($preparation);
    (new AdvanceFileSearchPreparation($preparation->run_id))->handle(app(LocalPreparationWork::class));
    expect($preparation->operations()->where('kind', 'finish_upload')->where('state', 'uncertain')->count())->toBe(1);
    $count = count(Http::recorded());
    expect(fn () => (new AdvanceFileSearchPreparation($preparation->run_id))->handle(app(LocalPreparationWork::class)))->toThrow(FileSearchCoordinationException::class);
    expect(trialCleanup($preparation, false))->toBe('needs_review')->and(count(Http::recorded()))->toBe($count);
});

test('uncertain DELETE is followed only by an exact GET and is never repeated when present', function () {
    $preparation = trialPreparation();
    $lost = false;
    trialProvider($preparation, function ($request, $intent) use (&$lost) {
        if ($intent->kind->value === 'delete_document' && ! $lost) {
            $lost = true;
            throw new ConnectionException('synthetic lost delete response');
        }

        return null;
    });
    trialReady($preparation);
    trialCleanup($preparation, false);
    trialCleanup($preparation);
    expect(trialCleanup($preparation, consent: false))->toBe('needs_review');
    expect(trialCleanup($preparation))->toBe('needs_review');
    expect(trialCleanup($preparation))->toBe('needs_review');
    trialCleanup($preparation);
    expect($preparation->operations()->whereNull('intent_id')->where('kind', 'delete_document')->count())->toBe(1)
        ->and($preparation->fresh()->cleaned_at)->toBeNull();
});

test('a started trial cannot change its run or original bytes and cannot disable its permission guard', function () {
    $preparation = trialPreparation();
    $gateway = new FileSearchGateway($preparation->run->configuration_snapshot['indexing_profile'], $preparation->run_id);
    config(['file_search.simulate_trial' => false]);
    Http::fake();
    expect(fn () => $gateway->getStore('fileSearchStores/synthetic-trial'))->toThrow(FileSearchCoordinationException::class);
    config(['file_search.simulate_trial' => true]);
    $original = $preparation->run->runDocuments->first()->document;
    Storage::disk('documents')->put($original->private_path, 'changed synthetic PDF bytes');
    expect(fn () => (new AdvanceFileSearchPreparation($preparation->run_id))->handle(app(LocalPreparationWork::class)))->toThrow(FileSearchCoordinationException::class);
    Http::assertNothingSent();
});

test('an unscoped gateway in a fresh worker cannot evade an issued trial by disabling the opt in', function () {
    trialPreparation();
    app()->instance(FileSearchTrial::class, new FileSearchTrial);
    config(['file_search.simulate_trial' => false]);
    Http::fake();
    expect(fn () => (new FileSearchGateway)->getStore('fileSearchStores/synthetic-trial'))->toThrow(FileSearchCoordinationException::class);
    Http::assertNothingSent();
});

test('no environment or concrete endpoint exemption can make a simulated trial usable for live transport', function (string $case) {
    [$run, $manifest] = trialInput();
    Http::fake();
    if ($case === 'endpoint') {
        Http::allowStrayRequests(['https://generativelanguage.googleapis.com/*']);
    } else {
        app()->instance('env', $case);
    }
    try {
        expect(fn () => app(FileSearchTrial::class)->installSimulation($manifest, 'synthetic-operator'))->toThrow(FileSearchCoordinationException::class);
        Http::assertNothingSent();
    } finally {
        app()->instance('env', 'testing');
    }
})->with(['local', 'production', 'endpoint']);

test('a permission for one run cannot authorize another run even with the same provider and operator', function () {
    trialPreparation();
    [$other] = trialInput();
    Http::fake();
    expect(fn () => app(RequestFileSearchPreparation::class)->handle($other->project->user, $other))->toThrow(FileSearchCoordinationException::class);
    Http::assertNothingSent();
});

test('direct gateway calls cannot replay an already consumed journal intent', function () {
    $preparation = trialPreparation();
    trialProvider($preparation, function ($request, $intent) use ($preparation) {
        if ($intent->kind->value === 'create_store') {
            $gateway = new FileSearchGateway($preparation->run->configuration_snapshot['indexing_profile'], $preparation->run_id);
            expect(fn () => $gateway->createStore('soa-'.$preparation->correlation_key))->toThrow(FileSearchCoordinationException::class);
        }

        return null;
    });
    (new AdvanceFileSearchPreparation($preparation->run_id))->handle(app(LocalPreparationWork::class));
    Http::assertSentCount(1);
});

test('a creation without a recoverable identity stays under review without a second POST or DELETE', function () {
    $preparation = trialPreparation();
    $attempts = 0;
    trialProvider($preparation, function ($request, $intent) use (&$attempts) {
        if ($intent->kind->value === 'create_store') {
            $attempts++;
            throw new ConnectionException('synthetic lost creation response');
        }

        return null;
    });
    (new AdvanceFileSearchPreparation($preparation->run_id))->handle(app(LocalPreparationWork::class));
    expect($preparation->operations()->where('state', 'uncertain')->count())->toBe(1)
        ->and(app(FileSearchTrial::class)->inspect($preparation->run_id))->toBe('cleanup_only');
    expect(trialCleanup($preparation, false))->toBe('needs_review');
    expect($preparation->fresh()->remote_store_name)->toBeNull()->and($preparation->fresh()->cleaned_at)->toBeNull();
    expect($attempts)->toBe(1)->and($preparation->operations()->where('state', 'dispatched')->count())->toBe(1);
});

test('insufficient pair margin stops before start without losing or repeating a session', function () {
    $preparation = trialPreparation();
    trialProvider($preparation);
    (new AdvanceFileSearchPreparation($preparation->run_id))->handle(app(LocalPreparationWork::class));
    Event::listen('eloquent.created: '.FileSearchOperation::class, function ($event) {
        if ($event->kind->value === 'start_upload' && $event->state->value === 'prepared') {
            app(FileSearchDocumentClock::class)->elapsed += 16;
        }
    });
    trialDue($preparation);
    (new AdvanceFileSearchPreparation($preparation->run_id))->handle(app(LocalPreparationWork::class));
    Http::assertSentCount(1);
    expect($preparation->operations()->where('kind', 'start_upload')->where('state', 'dispatched')->count())->toBe(0)
        ->and(app(FileSearchTrial::class)->inspect($preparation->run_id))->toBe('cleanup_only');
});

test('simulation command requires the approved application actor operator and manifest hash', function () {
    $preparation = trialPreparation();
    $manifest = json_decode(Storage::disk('local')->get('testing/file-search-trials/'.$preparation->run_id.'.json'), true)['manifest'];
    $arguments = ['run' => $preparation->run_id, '--user' => $preparation->run->project->user_id,
        '--operator' => 'synthetic-operator', '--manifest-sha256' => FileSearchTrial::fingerprint($manifest)];
    $this->artisan('file-search:trial-simulation', $arguments)->assertSuccessful();
    $this->artisan('file-search:trial-simulation', array_replace($arguments, ['--user' => 999999]))->assertFailed();
    $this->artisan('file-search:trial-simulation', array_replace($arguments, ['--operator' => 'unapproved']))->assertFailed();
    Http::assertNothingSent();
});

test('revocation during an already sent creation preserves its canonical identity without scheduling another send', function () {
    $preparation = trialPreparation();
    trialProvider($preparation, function ($request, $intent) use ($preparation) {
        if ($intent->kind->value === 'create_store') {
            app(FileSearchTrial::class)->revoke($preparation->run_id);
        }

        return null;
    });
    expect(fn () => (new AdvanceFileSearchPreparation($preparation->run_id))->handle(app(LocalPreparationWork::class)))
        ->toThrow(FileSearchCoordinationException::class, 'trial_revoked');
    expect($preparation->fresh()->remote_store_name)->toBe('fileSearchStores/synthetic-trial')
        ->and($preparation->operations()->where('kind', 'create_store')->where('state', 'confirmed')->count())->toBe(1)
        ->and($preparation->run->fresh()->status->value)->toBe('queued');
    Http::assertSentCount(1);
});

test('expiry during a suspended request preserves the received store as uncertain evidence without any replay', function () {
    $preparation = trialPreparation();
    trialProvider($preparation, function ($request, $intent) {
        if ($intent->kind->value === 'create_store') {
            app(FileSearchDocumentClock::class)->elapsed += 10801;
        }

        return null;
    });
    (new AdvanceFileSearchPreparation($preparation->run_id))->handle(app(LocalPreparationWork::class));
    $uncertain = $preparation->operations()->where('kind', 'create_store')->where('state', 'uncertain')->firstOrFail();
    expect($uncertain->getAttribute('received_store_evidence'))->toBe('fileSearchStores/synthetic-trial')
        ->and($preparation->fresh()->preparation_status->value)->toBe('needs_review')
        ->and($preparation->fresh()->cleaned_at)->toBeNull()
        ->and(fn () => trialCleanup($preparation, false))->toThrow(FileSearchCoordinationException::class, 'trial_expired_needs_review');
    Http::assertSentCount(1);
});

test('revocation after upload start preserves its result and prevents a finalization barrier and POST', function () {
    $preparation = trialPreparation();
    trialProvider($preparation, function ($request, $intent) use ($preparation) {
        if ($intent->kind->value === 'start_upload') {
            app(FileSearchTrial::class)->revoke($preparation->run_id);
        }

        return null;
    });
    (new AdvanceFileSearchPreparation($preparation->run_id))->handle(app(LocalPreparationWork::class));
    trialDue($preparation);
    (new AdvanceFileSearchPreparation($preparation->run_id))->handle(app(LocalPreparationWork::class));
    expect($preparation->operations()->where('kind', 'start_upload')->where('state', 'confirmed')->count())->toBe(1)
        ->and($preparation->operations()->where('kind', 'finish_upload')->where('state', 'dispatched')->count())->toBe(0)
        ->and($preparation->fresh()->preparation_status->value)->toBe('needs_review');
    Http::assertSentCount(2);
});

test('revocation between the initial permission check and final gateway consumption is reread under lock', function () {
    $preparation = trialPreparation();
    Http::fake();
    app(FileSearchProviderLock::class)->exclusive($preparation->getAttribute('provider_project_key'), function ($lease) use ($preparation) {
        $admission = app(FileSearchAdmission::class);
        $owner = $preparation->run->project->user;
        $claim = $admission->claim($owner, $preparation->run_id, $lease);
        $admission->recordDispatchBarrier($owner, $claim, $lease, authorized: true, simulation: true);
        $reads = 0;
        Event::listen('eloquent.retrieved: '.FileSearchProviderControl::class, function () use (&$reads, $preparation) {
            // First read validates identity; the next reads the busy intent after inspect().
            if (++$reads === 2) {
                app(FileSearchTrial::class)->revoke($preparation->run_id);
            }
        });
        $gateway = new FileSearchGateway($preparation->run->configuration_snapshot['indexing_profile'], $preparation->run_id);
        expect(fn () => $gateway->createStore('soa-'.$preparation->correlation_key))
            ->toThrow(FileSearchCoordinationException::class, 'trial_revoked');
        expect($reads)->toBe(2);
    });
    Http::assertNothingSent();
});

/** Deliver exactly the job/date emitted by the application, without consulting provider eligibility. */
function trialDeliverScheduled(int $position): AdvanceFileSearchPreparation
{
    $jobs = Bus::dispatched(AdvanceFileSearchPreparation::class)->values();
    expect($jobs->count())->toBeGreaterThan($position);
    $job = $jobs[$position];
    $clock = app(FileSearchDocumentClock::class);
    if ($job->delay !== null) {
        expect($job->delay)->toBeInstanceOf(DateTimeInterface::class);
        $clock->elapsed += max(0, $clock->now()->diffInSeconds($job->delay, false));
    }
    $job->handle(app(LocalPreparationWork::class));

    return $job;
}

test('stopping cannot overwrite a revocation between inspection and the locked transition', function () {
    $preparation = trialPreparation();
    Http::fake();
    $trial = app(FileSearchTrial::class);
    expect($trial->inspect($preparation->run_id))->toBe('preparation');
    $disk = Storage::disk('local');
    $interleaved = false;
    $proxy = Mockery::mock($disk);
    $proxy->shouldReceive('path')->andReturnUsing(function ($path) use ($disk, $trial, $preparation, &$interleaved) {
        $functions = array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), 'function');
        // Interleave a second operator after inspect() released its file lock,
        // immediately before stopPreparation() opens the file for its transition.
        if (! $interleaved && in_array('stopPreparation', $functions, true)
            && ! in_array('inspect', $functions, true) && ! in_array('identity', $functions, true)) {
            $interleaved = true;
            $trial->revoke($preparation->run_id);
        }

        return $disk->path($path);
    });
    Storage::getFacadeRoot()->set('local', $proxy);
    $failure = null;
    try {
        $trial->stopPreparation($preparation->run_id);
    } catch (FileSearchCoordinationException $exception) {
        $failure = $exception->reason;
    } finally {
        Storage::getFacadeRoot()->set('local', $disk);
    }
    $state = json_decode($disk->get('testing/file-search-trials/'.$preparation->run_id.'.json'), true);
    expect($interleaved)->toBeTrue()->and($state['phase'])->toBe('revoked')->and($failure)->toBe('trial_revoked');
    $trial->revoke($preparation->run_id); // Revocation itself remains idempotent.
    expect(fn () => $trial->stopPreparation($preparation->run_id))->toThrow(FileSearchCoordinationException::class, 'trial_revoked')
        ->and(fn () => (new AdvanceFileSearchPreparation($preparation->run_id))->handle(app(LocalPreparationWork::class)))->toThrow(FileSearchCoordinationException::class, 'trial_revoked')
        ->and(fn () => app(FileSearchAdmission::class)->cleanup($preparation->run->project->user, $preparation->run_id))->toThrow(FileSearchCoordinationException::class, 'trial_revoked')
        ->and(fn () => (new FileSearchGateway($preparation->run->configuration_snapshot['indexing_profile'], $preparation->run_id))->createStore('soa-'.$preparation->correlation_key))->toThrow(FileSearchCoordinationException::class, 'trial_revoked');
    Http::assertNothingSent();
});

test('valid stop and revocation transitions remain idempotent and never reopen preparation', function () {
    $preparation = trialPreparation();
    Http::fake();
    $trial = app(FileSearchTrial::class);
    $trial->stopPreparation($preparation->run_id);
    $trial->stopPreparation($preparation->run_id);
    expect($trial->inspect($preparation->run_id))->toBe('cleanup_only');
    $trial->revoke($preparation->run_id);
    $trial->revoke($preparation->run_id);
    expect(fn () => $trial->stopPreparation($preparation->run_id))->toThrow(FileSearchCoordinationException::class, 'trial_revoked')
        ->and(fn () => $trial->inspect($preparation->run_id))->toThrow(FileSearchCoordinationException::class, 'trial_revoked');
    Http::assertNothingSent();
});

test('fast responses reach ready using only actual scheduled document and inventory jobs then confirm cleanup', function () {
    $preparation = trialPreparation();
    $run = $preparation->run->getAttributes();
    trialProvider($preparation);
    for ($i = 0; $i < 13; $i++) {
        trialDeliverScheduled($i);
        expect(Bus::dispatched(AdvanceFileSearchPreparation::class)->count())->toBe(min($i + 2, 13));
    }
    expect($preparation->fresh()->preparation_status->value)->toBe('ready')
        ->and($preparation->documents()->where('provider_state', 'STATE_ACTIVE')->count())->toBe(5)
        ->and($preparation->operations()->where('kind', 'get_store')->where('state', 'confirmed')->count())->toBe(1)
        ->and($preparation->operations()->where('kind', 'list_documents')->where('state', 'confirmed')->count())->toBe(1)
        ->and($preparation->run->fresh()->getAttributes())->toEqual($run);
    $checkpoint = $preparation->fresh()->getAttribute('verification_checkpoint');
    for ($i = 0; $i < 19; $i++) {
        $clock = app(FileSearchDocumentClock::class);
        $clock->elapsed += 20; // Explicit manual D cadence; preparation above used emitted delays only.
        app(FileSearchAdmission::class)->cleanup($preparation->run->project->user, $preparation->run_id, $i !== 0, true);
    }
    $after = $preparation->fresh()->getAttribute('verification_checkpoint');
    unset($after['cleanup']);
    expect($after)->toEqual($checkpoint)
        ->and($preparation->fresh()->cleanup_status->value)->toBe('completed')
        ->and($preparation->fresh()->cleaned_at)->not->toBeNull()
        ->and($preparation->operations()->where('error_code', 'cleanup_absence_confirmed')->where('http_status', 404)->count())->toBe(6)
        ->and($preparation->run->fresh()->getAttributes())->toEqual($run)
        ->and(fn () => app(FileSearchTrial::class)->inspect($preparation->run_id))->toThrow(FileSearchCoordinationException::class, 'trial_revoked');
});

test('a deferred trial job retains exactly one eligible continuation despite an early duplicate', function (bool $inventory) {
    $preparation = trialPreparation();
    trialProvider($preparation);
    $position = $inventory ? 11 : 1;
    for ($i = 0; $i < $position; $i++) {
        trialDeliverScheduled($i);
    }
    $job = Bus::dispatched(AdvanceFileSearchPreparation::class)->values()[$position];
    $later = CarbonImmutable::instance($job->delay)->addSeconds(20);
    $preparation->fresh()->providerControl->forceFill(['next_request_at' => $later])->save();
    $sent = count(Http::recorded());
    trialDeliverScheduled($position);
    expect(count(Http::recorded()))->toBe($sent)
        ->and(Bus::dispatched(AdvanceFileSearchPreparation::class)->count())->toBe($position + 2);
    $replacement = Bus::dispatched(AdvanceFileSearchPreparation::class)->last();
    expect($replacement->delay->equalTo($later))->toBeTrue();
    $job->handle(app(LocalPreparationWork::class));
    expect(Bus::dispatched(AdvanceFileSearchPreparation::class)->count())->toBe($position + 2)
        ->and(count(Http::recorded()))->toBe($sent);
    trialDeliverScheduled($position + 1);
    expect(count(Http::recorded()))->toBeGreaterThan($sent);
})->with(['documents' => false, 'inventory' => true]);

test('a deferred continuation cannot schedule preparation beyond its fixed window', function (bool $permissionExpiry) {
    if ($permissionExpiry) {
        [$run, $manifest] = trialInput();
        $issued = app(FileSearchDocumentClock::class)->now()->utc()->subSeconds(7200);
        $manifest['issued_at'] = $issued->format('Y-m-d\TH:i:s.u\Z');
        $manifest['expires_at'] = $issued->addSeconds(10800)->format('Y-m-d\TH:i:s.u\Z');
        app(FileSearchTrial::class)->installSimulation($manifest, 'synthetic-operator');
        $preparation = app(RequestFileSearchPreparation::class)->handle($run->project->user, $run);
        $deadline = CarbonImmutable::parse($manifest['expires_at']);
    } else {
        $preparation = trialPreparation();
        $deadline = $preparation->getAttribute('requested_at')->addSeconds(7200);
    }
    trialProvider($preparation);
    trialDeliverScheduled(0);
    $preparation->fresh()->providerControl->forceFill(['next_request_at' => $deadline])->save();
    trialDeliverScheduled(1);
    expect(Bus::dispatched(AdvanceFileSearchPreparation::class)->count())->toBe(2)
        ->and($preparation->fresh()->getAttribute('next_action_at'))->toBeNull()
        ->and(app(FileSearchTrial::class)->inspect($preparation->run_id))->toBe('cleanup_only');
    Http::assertSentCount(1);
})->with(['preparation window' => false, 'permission lifetime' => true]);

test('failed reads retain paced scheduled continuations without replaying uploads', function (bool $inventory) {
    $preparation = trialPreparation();
    $failed = false;
    trialProvider($preparation, function ($request, $intent) use ($inventory, &$failed) {
        if (! $failed && $intent->kind->value === ($inventory ? 'get_store' : 'get_document')) {
            $failed = true;
            app(FileSearchDocumentClock::class)->elapsed += 3;
            throw new ConnectionException('Synthetic read result lost.');
        }

        return null;
    });
    for ($i = 0; $i < 14; $i++) {
        trialDeliverScheduled($i);
        expect(Bus::dispatched(AdvanceFileSearchPreparation::class)->count())->toBe(min($i + 2, 14));
    }
    expect($failed)->toBeTrue()->and($preparation->fresh()->preparation_status->value)->toBe('ready')
        ->and($preparation->operations()->where('kind', 'create_store')->where('state', 'dispatched')->count())->toBe(1)
        ->and($preparation->operations()->where('kind', 'start_upload')->where('state', 'dispatched')->count())->toBe(5)
        ->and($preparation->operations()->where('kind', 'finish_upload')->where('state', 'dispatched')->count())->toBe(5)
        ->and($preparation->run->fresh()->status->value)->toBe('queued')
        ->and($preparation->run->fresh()->started_at)->toBeNull();
})->with(['documents' => false, 'inventory' => true]);

/** Use the real database clock epoch, with deterministic subsecond delivery times. */
function trialDatabaseClock(): InventorySimulationClock
{
    $base = CarbonImmutable::parse(DB::selectOne('select clock_timestamp() as instant')->instant)->startOfSecond()->addMicroseconds(900000);
    $clock = new class($base) extends InventorySimulationClock
    {
        public function now(): CarbonImmutable
        {
            $now = parent::now();
            Carbon::setTestNow($now);

            return $now;
        }
    };
    app()->instance(FileSearchDocumentClock::class, $clock);
    $clock->now();

    return $clock;
}

/** Fire and acknowledge the actual queued payload through Laravel's CallQueuedHandler. */
function trialDatabaseDelivery(): void
{
    $row = DB::table('jobs')->where('queue', 'file-search-trial-simulation')->orderBy('id')->first();
    expect($row)->not->toBeNull();
    $clock = app(FileSearchDocumentClock::class);
    $delivery = CarbonImmutable::createFromTimestampUTC($row->available_at);
    expect($delivery->gte($clock->now()))->toBeTrue();
    // The timestamp persisted by DatabaseQueue is the delivery time; never consult eligibility here.
    $clock->elapsed = $clock->base->diffInSeconds($delivery, false);
    $clock->now();
    $reserved = app('queue')->connection('file_search_trial_simulation')->pop();
    expect($reserved)->not->toBeNull();
    $reserved->fire();
    expect($reserved->isDeleted())->toBeTrue();
}

test('database queue preserves an eligible document or inventory continuation at its actual delivery', function (int $position) {
    $clock = trialDatabaseClock();
    $preparation = trialPreparation();
    trialProvider($preparation);
    // Establish each stage with the existing fixtures; the delivery under regression is real SQL.
    for ($i = 0; $i < $position; $i++) {
        trialDeliverScheduled($i);
    }
    $exact = $preparation->fresh()->getAttribute('next_action_at');
    expect($exact->format('u'))->not->toBe('000000');
    Bus::swap(Bus::getFacadeRoot()->dispatcher);
    LocalPreparationWork::dispatch($preparation->run_id, $exact);
    $row = DB::table('jobs')->sole();
    expect($row->available_at)->toBe($exact->getTimestamp() + 1)
        ->and($preparation->fresh()->getAttribute('next_action_at')->equalTo($exact))->toBeTrue();
    $connection = app('queue')->connection('file_search_trial_simulation');
    $clock->elapsed = $clock->base->diffInSeconds($exact->startOfSecond(), false);
    $clock->now();
    expect($connection->pop())->toBeNull();
    $sent = count(Http::recorded());
    // An unsolicited early duplicate must not consume or duplicate the pending continuation.
    $connection->push(new AdvanceFileSearchPreparation($preparation->run_id));
    $duplicate = $connection->pop();
    expect($duplicate)->not->toBeNull();
    $duplicate->fire();
    expect(count(Http::recorded()))->toBe($sent)->and($connection->size())->toBe(1);
    trialDatabaseDelivery();
    expect(count(Http::recorded()))->toBeGreaterThan($sent)->and($connection->size())->toBe(1);
    $sent = count(Http::recorded());
    $next = $preparation->fresh()->getAttribute('next_action_at');
    $connection->push(new AdvanceFileSearchPreparation($preparation->run_id));
    $connection->pop()->fire();
    expect(count(Http::recorded()))->toBe($sent)
        ->and($connection->size())->toBe(1)
        ->and($preparation->fresh()->getAttribute('next_action_at')->equalTo($next))->toBeTrue();
})->with(['documents' => 1, 'inventory' => 11]);

test('database dispatch rounds only fractional seconds and preserves internal precision', function (int $microseconds) {
    $clock = trialDatabaseClock();
    $preparation = trialPreparation();
    trialProvider($preparation);
    trialDeliverScheduled(0);
    $exact = $clock->now()->startOfSecond()->addSeconds(21)->addMicroseconds($microseconds);
    $preparation->forceFill(['next_action_at' => $exact])->save();
    $preparation->providerControl->forceFill(['next_request_at' => $exact])->save();
    Bus::swap(Bus::getFacadeRoot()->dispatcher);
    LocalPreparationWork::dispatch($preparation->run_id, $exact);
    expect(DB::table('jobs')->sole()->available_at)->toBe($exact->getTimestamp() + ($microseconds === 0 ? 0 : 1))
        ->and($preparation->fresh()->getAttribute('next_action_at')->equalTo($exact))->toBeTrue()
        ->and($preparation->fresh()->providerControl->getAttribute('next_request_at')->equalTo($exact))->toBeTrue();
    trialDatabaseDelivery();
    expect($preparation->documents()->whereNotNull('remote_document_name')->count())->toBe(1)
        ->and(DB::table('jobs')->count())->toBe(1);
})->with(['exact second' => 0, 'fractional second' => 900000]);

test('real database jobs reach ready and exact cleanup without lost continuations or manual recovery', function () {
    trialDatabaseClock();
    Bus::swap(Bus::getFacadeRoot()->dispatcher);
    $preparation = trialPreparation();
    $run = $preparation->run->getAttributes();
    trialProvider($preparation);
    // First request is immediate; all twelve continuations use the real queue records.
    $initial = app('queue')->connection('file_search_trial_simulation')->pop();
    expect($initial)->not->toBeNull();
    $initial->fire();
    for ($i = 1; $i < 13; $i++) {
        expect(DB::table('jobs')->count())->toBe(1);
        trialDatabaseDelivery();
    }
    expect(DB::table('jobs')->count())->toBe(0)
        ->and($preparation->fresh()->preparation_status->value)->toBe('ready')
        ->and($preparation->documents()->where('provider_state', 'STATE_ACTIVE')->count())->toBe(5)
        ->and($preparation->run->fresh()->getAttributes())->toEqual($run);
    $clock = app(FileSearchDocumentClock::class);
    for ($i = 0; $i < 19; $i++) {
        $clock->elapsed += 20;
        app(FileSearchAdmission::class)->cleanup($preparation->run->project->user, $preparation->run_id, $i !== 0, true);
    }
    expect($preparation->fresh()->cleanup_status->value)->toBe('completed')
        ->and($preparation->fresh()->cleaned_at)->not->toBeNull()
        ->and($preparation->operations()->where('error_code', 'cleanup_absence_confirmed')->where('http_status', 404)->count())->toBe(6)
        ->and($preparation->run->fresh()->getAttributes())->toEqual($run)
        ->and(fn () => app(FileSearchTrial::class)->inspect($preparation->run_id))->toThrow(FileSearchCoordinationException::class, 'trial_revoked');
});

test('rounding a continuation beyond preparation or permission expiry stops dispatch', function (bool $inventory, bool $permissionExpiry) {
    trialDatabaseClock();
    if ($permissionExpiry) {
        [$run, $manifest] = trialInput();
        $issued = app(FileSearchDocumentClock::class)->now()->utc()->subSeconds(7200);
        $manifest['issued_at'] = $issued->format('Y-m-d\TH:i:s.u\Z');
        $manifest['expires_at'] = $issued->addSeconds(10800)->format('Y-m-d\TH:i:s.u\Z');
        app(FileSearchTrial::class)->installSimulation($manifest, 'synthetic-operator');
        $preparation = app(RequestFileSearchPreparation::class)->handle($run->project->user, $run);
        $deadline = CarbonImmutable::parse($manifest['expires_at']);
    } else {
        $preparation = trialPreparation();
        $deadline = $preparation->getAttribute('requested_at')->addSeconds(7200);
    }
    trialProvider($preparation);
    $position = $inventory ? 11 : 1;
    for ($i = 0; $i < $position; $i++) {
        trialDeliverScheduled($i);
    }
    $later = $deadline->subMilliseconds(100);
    expect($later->lt($deadline))->toBeTrue()->and($later->ceilSecond()->gte($deadline))->toBeTrue();
    $preparation->fresh()->providerControl->forceFill(['next_request_at' => $later])->save();
    $sent = count(Http::recorded());
    $job = Bus::dispatched(AdvanceFileSearchPreparation::class)->values()[$position];
    Bus::swap(Bus::getFacadeRoot()->dispatcher);
    LocalPreparationWork::dispatch($preparation->run_id, $job->delay);
    trialDatabaseDelivery();
    expect($preparation->fresh()->getAttribute('next_action_at'))->toBeNull()
        ->and(app(FileSearchTrial::class)->inspect($preparation->run_id))->toBe('cleanup_only')
        ->and(count(Http::recorded()))->toBe($sent)
        ->and(DB::table('jobs')->count())->toBe(0);
})->with(['documents' => false, 'inventory' => true])->with(['preparation window' => false, 'permission lifetime' => true]);

test('rounding beyond an identified upload window preserves evidence for review without another job', function () {
    trialDatabaseClock();
    $preparation = trialPreparation();
    trialProvider($preparation);
    trialDeliverScheduled(0);
    trialDeliverScheduled(1);
    $upload = $preparation->operations()->where('kind', 'start_upload')->where('state', 'dispatched')->sole();
    $document = $preparation->documents()->findOrFail($upload->run_document_id);
    $identity = $document->getAttribute('remote_document_name');
    $deadline = CarbonImmutable::parse($upload->created_at)->addSeconds(600);
    $later = $deadline->subMicrosecond();
    expect($later->lt($deadline))->toBeTrue()->and($later->ceilSecond()->gte($deadline))->toBeTrue();
    $preparation->fresh()->providerControl->forceFill(['next_request_at' => $later])->save();
    $due = Bus::dispatched(AdvanceFileSearchPreparation::class)->values()[2]->delay;
    Bus::swap(Bus::getFacadeRoot()->dispatcher);
    LocalPreparationWork::dispatch($preparation->run_id, $due);
    $sent = count(Http::recorded());
    trialDatabaseDelivery();
    expect(DB::table('jobs')->count())->toBe(0)
        ->and(count(Http::recorded()))->toBe($sent)
        ->and($preparation->fresh()->preparation_status->value)->toBe('needs_review')
        ->and($preparation->fresh()->getAttribute('next_action_at'))->toBeNull()
        ->and($document->fresh()->getAttribute('remote_document_name'))->toBe($identity)
        ->and($document->fresh()->getAttribute('error_code'))->toBe('document_window_exhausted')
        ->and(app(FileSearchTrial::class)->inspect($preparation->run_id))->toBe('cleanup_only');
});

test('responseEnded diagnostics preserve primary transport failure and never expose journal exception text', function (bool $primaryFailure) {
    $p = trialPreparation();
    $clock = app(FileSearchDocumentClock::class);
    $records = [];
    Log::shouldReceive('warning')->andReturnUsing(function ($label, $record) use (&$records) {
        $records[] = $record;
    });
    Http::fake(function () use ($primaryFailure) {
        $broken = Mockery::mock(FileSearchDocumentClock::class);
        $broken->shouldReceive('now')->andThrow(new RuntimeException('NEVER-LOG-THIS'));
        app()->instance(FileSearchDocumentClock::class, $broken);
        if ($primaryFailure) {
            throw new FileSearchException(FileSearchFailure::ResponseLimit, true);
        }

        return Http::response(['name' => 'fileSearchStores/end-failure'], 200);
    });
    try {
        app(FileSearchProviderLock::class)->exclusive($p->getAttribute('provider_project_key'), function ($lease) use ($p, $primaryFailure) {
            $admission = app(FileSearchAdmission::class);
            $claim = $admission->claim($p->run->project->user, $p->run_id, $lease);
            $admission->recordDispatchBarrier($p->run->project->user, $claim, $lease, authorized: true, simulation: true);
            try {
                (new FileSearchGateway($p->run->configuration_snapshot['indexing_profile'], runId: $p->run_id))->createStore('soa-'.$p->correlation_key);
                test()->fail('Expected failure');
            } catch (FileSearchException $error) {
                expect($error->failure)->toBe($primaryFailure ? FileSearchFailure::ResponseLimit : FileSearchFailure::Transport)
                    ->and($error->httpStatus)->toBe($primaryFailure ? null : 200)->and($error->outcomeUncertain)->toBeTrue()->and($error->getPrevious())->toBeNull();
            }
        });
    } finally {
        app()->instance(FileSearchDocumentClock::class, $clock);
    }
    expect(array_column($records, 'category'))->toContain('response_ended')->and(json_encode($records))->not->toContain('NEVER-LOG-THIS');
    Http::assertSentCount($primaryFailure ? 0 : 1);
})->with([false, true]);
