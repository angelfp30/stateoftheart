<?php

use App\Actions\RequestAuthorizedWebAnalysis;
use App\Actions\RequestFileSearchPreparation;
use App\Enums\AnalysisRunStatus;
use App\Models\AnalysisRun;
use App\Models\FileSearchOperation;
use App\Models\RunFileSearch;
use App\Models\RunScientificProcessing;
use App\Models\RunStage;
use App\Services\Analysis\ScientificProfile;
use App\Services\FileSearch\FileSearchAdmission;
use App\Services\FileSearch\FileSearchCoordinationException;
use App\Services\FileSearch\FileSearchTrialWorker;
use App\Services\FileSearch\RunOneAdministrativeClosure as ClosureService;
use App\Services\FileSearch\RunThreeClosureEvidence;
use App\Services\Operations\SupervisedTrialPacket as Packet;
use App\Services\Operations\SupervisedTrialRuntime;
use App\Services\Operations\SystemdWorkerBoundary;
use App\Services\Operations\WebAnalysisApproval;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Support\AnalysisRunFixtures;
use Tests\Support\FileSearchSignedFixture;
use Tests\Support\SupervisedTrialFixtures as F;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(DatabaseMigrations::class);

beforeEach(function () {
    // Match CI: timezone-less query-builder bindings must not mask invalid fixture dates.
    DB::statement("SET TIME ZONE 'UTC'");
    $shape = DB::selectOne("SELECT convalidated, pg_get_constraintdef(oid) AS definition FROM pg_constraint
        WHERE conrelid='run_file_search'::regclass AND conname='rfs_operational_shape'");
    expect($shape?->convalidated)->toBeTrue()
        ->and($shape?->definition)->toContain('next_action_at >= requested_at', 'requested_at >= created_at', 'requested_at <= updated_at');
    Http::preventStrayRequests();
    Http::fake();
    Bus::fake();
    Storage::fake('documents');
    $this->dir = storage_path('app/private/admin-closure-'.Str::uuid());
    mkdir($this->dir, 0700, true);
    $project = AnalysisRunFixtures::project(7);
    $plan = F::plan((int) $project->documents()->sum('size'));
    file_put_contents($this->dir.'/plan.json', Packet::json($plan));
    $exit = Artisan::call('file-search:trial-packet', ['project' => $project->id, '--owner' => $project->user_id,
        '--document' => AnalysisRunFixtures::ids($project), '--key' => (string) Str::uuid(), '--plan' => $this->dir.'/plan.json',
        '--out' => $this->dir.'/packet.json', '--release-sha' => str_repeat('a', 40), '--fixture' => true]);
    $this->assertSame(0, $exit, Artisan::output());
    $packet = Packet::read($this->dir.'/packet.json');
    $this->initialPacket = $packet;
    $run = AnalysisRun::query()->findOrFail($packet['manifest']['run_id']);
    expect($run->id)->toBe(1);
    config(['file_search.provider_project_key' => $plan['provider_project_key'], 'file_search.operational_policy' => $plan['policy']]);
    $p = app(RequestFileSearchPreparation::class)->handle($project->user, $run);
    $p->forceFill(['preparation_status' => 'preparing', 'remote_store_name' => 'fileSearchStores/incident'])->save();
    $doc = $p->documents()->firstOrFail();
    DB::transaction(function () use ($p, $doc) {
        foreach (['create_store', 'start_upload', 'finish_upload'] as $kind) {
            $base = ['run_id' => 1, 'run_document_id' => $kind === 'create_store' ? null : $doc->run_document_id,
                'event_key' => (string) Str::uuid(), 'subject_key' => $kind === 'create_store' ? 'store' : 'document:'.$doc->run_document_id,
                'kind' => $kind, 'state' => 'prepared', 'request_fingerprint' => hash('sha256', $kind), 'remote_store_name' => $p->remote_store_name];
            $root = (new FileSearchOperation)->forceFill($base);
            $root->save();
            foreach (['dispatched', $kind === 'finish_upload' ? 'uncertain' : 'confirmed'] as $state) {
                (new FileSearchOperation)->forceFill([...$base, 'event_key' => (string) Str::uuid(), 'intent_id' => $root->id, 'state' => $state, 'error_code' => $state === 'uncertain' ? 'document_outcome_unknown' : null])->save();
            }
        }
    });
    $doc->forceFill(['status' => 'uploading'])->save();
    $doc->forceFill(['status' => 'needs_review', 'error_code' => 'document_session_or_result_lost'])->save();
    $p->forceFill(['preparation_status' => 'needs_review', 'next_action_at' => null, 'error_code' => 'document_session_or_result_lost'])->save();
    $p->providerControl->forceFill(['pause_code' => 'store_uncertain', 'paused_until' => null])->save();
    // Sign an already expired fictitious contract. Audit verification must not renew it.
    $issued = new DateTimeImmutable('-16000 seconds');
    $packet['created_at'] = $issued->modify('-1 second')->format('Y-m-d\TH:i:s.u\Z');
    $packet['manifest']['issued_at'] = $issued->format('Y-m-d\TH:i:s.u\Z');
    $packet['manifest']['expires_at'] = $issued->modify('+15000 seconds')->format('Y-m-d\TH:i:s.u\Z');
    [$private, $public, $password] = F::keys();
    $payload = ['purpose' => 'file-search-fictitious-v1', 'manifest' => $packet['manifest']];
    openssl_sign(Packet::json($payload), $signature, openssl_pkey_get_private($private, $password), OPENSSL_ALGO_SHA256);
    $approved = Packet::json([...$payload, 'signature' => base64_encode($signature)]);
    file_put_contents($this->dir.'/packet.json', Packet::json($packet));
    file_put_contents($this->dir.'/approved.json', $approved);
    file_put_contents($this->dir.'/authority.pub', $public);
    $auth = hash('sha256', $approved);
    $roots = $p->operations()->whereNull('intent_id')->pluck('id')->all();
    $used = [];
    $journal = '';
    for ($i = 0; $i < 7; $i++) {
        if ($i % 2 === 1) {
            $used[$roots[intdiv($i, 2)]] = 'preparation';
        }
        $journal .= Packet::json(['authorization' => $auth, 'sequence' => $i, 'phase' => 'preparation', 'used' => $used, 'last_end' => null])."\n";
    }
    file_put_contents($this->dir.'/state.jsonl', $journal);
    $service = new ClosureService($this->dir);
    app()->instance(ClosureService::class, $service);
    $receipt = ['version' => 1, 'run' => 1, 'provider_project_key' => $plan['provider_project_key'], 'store' => $p->remote_store_name,
        'document' => $p->remote_store_name.'/documents/incident', 'display_name' => 'soa-'.$doc->correlation_key,
        'size_bytes' => $run->runDocuments()->first()->size_snapshot, 'mime_type' => 'application/pdf', 'actor' => 'synthetic_admin',
        'authorization_sha256' => $auth, 'journal_sha256' => hash('sha256', $journal), 'operations_sha256' => $service->inspect()['operations_sha256']];
    $remote = ['name' => $receipt['document'], 'displayName' => $receipt['display_name'], 'sizeBytes' => (string) $receipt['size_bytes'], 'mimeType' => 'application/pdf', 'state' => 'STATE_ACTIVE'];
    $expected = [['GET', $receipt['store'], 200], ['LIST', $receipt['store'], 200], ['GET', $receipt['document'], 200],
        ['DELETE', $receipt['document'], 200], ['GET', $receipt['document'], 404], ['LIST', $receipt['store'], 200], ['DELETE', $receipt['store'], 200], ['GET', $receipt['store'], 404]];
    foreach ($expected as $i => [$method, $resource, $status]) {
        $body = match ($i) {
            0 => ['name' => $receipt['store']], 1 => ['documents' => [$remote]], 2 => $remote,
            4, 7 => ['error' => ['code' => 404, 'status' => 'NOT_FOUND']], default => []
        };
        $bytes = Packet::json($body);
        file_put_contents($this->dir.'/evidence-'.$i.'.json', $bytes);
        $receipt['steps'][] = ['method' => $method, 'resource' => $resource, 'status' => $status, 'at' => gmdate('c'), 'evidence_sha256' => hash('sha256', $bytes),
            'documents' => $i === 1 ? [$receipt['document']] : [], 'next_page_token' => null, 'force' => false];
    }
    file_put_contents($this->dir.'/closure.json', Packet::json($receipt));
    $this->receipt = $receipt;
    $this->service = $service;
});

afterEach(function () {
    foreach ([$this->dir.'/web-next', $this->dir.'/run-3', $this->dir.'/run-2', $this->dir] as $dir) {
        if (! is_dir($dir)) {
            continue;
        }
        foreach (glob($dir.'/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($dir);
    }
});

function closeSyntheticIncident($test): void
{
    $sha = hash_file('sha256', $test->dir.'/closure.json');
    $test->service->close($sha, 'CLOSE-RUN-1:'.$sha);
}

test('expired incident closes administratively without HTTP history edits journal writes or capacity refunds', function () {
    $run = AnalysisRun::query()->findOrFail(1);
    $snapshot = [...ScientificProfile::providerSnapshot(7, 'http_fake'),
        'authorization_ref' => $this->receipt['authorization_sha256'], 'provider_project_key' => $this->receipt['provider_project_key'],
        'input_fingerprint' => $run->input_fingerprint];
    $science = (new RunScientificProcessing)->forceFill(['run_id' => 1, 'requested_by_user_id' => $run->project->user_id,
        'snapshot' => $snapshot, 'fingerprint' => hash('sha256', Packet::json($snapshot)), 'status' => 'waiting']);
    $science->save();

    $before = FileSearchOperation::query()->orderBy('id')->get()->map->getRawOriginal()->all();
    $journal = file_get_contents($this->dir.'/state.jsonl');
    closeSyntheticIncident($this);
    $p = RunFileSearch::query()->findOrFail(1);
    expect($p->preparation_status->value)->toBe('cancelled')->and($p->cleanup_status->value)->toBe('not_requested')
        ->and($p->cleaned_at)->toBeNull()->and($p->getAttribute('error_code'))->toBe(ClosureService::CLOSED)
        ->and($p->providerControl->getAttribute('pause_code'))->toBeNull()->and($p->run->status)->toBe(AnalysisRunStatus::Cancelled)
        ->and($this->service->verified($p))->toBeTrue()
        ->and(FileSearchOperation::query()->where('id', '<=', 9)->orderBy('id')->get()->map->getRawOriginal()->all())->toBe($before)
        ->and(FileSearchOperation::query()->count())->toBe(33)
        ->and(file_get_contents($this->dir.'/state.jsonl'))->toBe($journal);
    expect($science->fresh()->status)->toBe('cancelled')->and($science->fresh()->requests_reserved)->toBe(0)
        ->and($science->fresh()->snapshot)->toBe($snapshot);
    closeSyntheticIncident($this); // Local idempotence, no appended remote confirmations.
    $capacity = new ReflectionMethod(FileSearchAdmission::class, 'capacity');
    expect(fn () => $capacity->invoke(app(FileSearchAdmission::class), $p->providerControl, 2, CarbonImmutable::now(), $p->execution_policy_snapshot, 76))
        ->toThrow(FileSearchCoordinationException::class); // 3 original + 8 administrative + 76 > 86; no refund.
    $project = $p->run->project;
    $exit = Artisan::call('file-search:trial-packet', ['project' => $project->id, '--owner' => $project->user_id,
        '--document' => AnalysisRunFixtures::ids($project), '--key' => (string) Str::uuid(), '--plan' => $this->dir.'/plan.json',
        '--out' => $this->dir.'/next-packet.json', '--release-sha' => str_repeat('b', 40), '--fixture' => true]);
    $this->assertSame(0, $exit, Artisan::output());
    Http::assertNothingSent();
});

test('closure rejects changed evidence signature confirmation history and live work without changing state', function () {
    $original = file_get_contents($this->dir.'/evidence-7.json');
    file_put_contents($this->dir.'/evidence-7.json', '{}');
    expect(fn () => closeSyntheticIncident($this))->toThrow(RuntimeException::class);
    file_put_contents($this->dir.'/evidence-7.json', $original);
    $bytes = file_get_contents($this->dir.'/closure.json');
    $receipt = $this->receipt;
    $badBody = Packet::json(['error' => ['code' => 403, 'status' => 'PERMISSION_DENIED']]);
    file_put_contents($this->dir.'/evidence-7.json', $badBody);
    $receipt['steps'][7]['evidence_sha256'] = hash('sha256', $badBody);
    file_put_contents($this->dir.'/closure.json', Packet::json($receipt));
    expect(fn () => closeSyntheticIncident($this))->toThrow(RuntimeException::class);
    file_put_contents($this->dir.'/evidence-7.json', $original);
    file_put_contents($this->dir.'/closure.json', $bytes);

    $signature = file_get_contents($this->dir.'/approved.json');
    file_put_contents($this->dir.'/approved.json', '{}');
    expect(fn () => closeSyntheticIncident($this))->toThrow(RuntimeException::class);
    file_put_contents($this->dir.'/approved.json', $signature);
    expect(fn () => $this->service->close(str_repeat('0', 64), 'CLOSE-RUN-1:'.str_repeat('0', 64)))->toThrow(RuntimeException::class);
    $p = RunFileSearch::query()->findOrFail(1);
    $token = (string) Str::uuid();
    $p->forceFill(['lease_token' => $token, 'lease_expires_at' => now()->addSeconds(105)])->save();
    $p->providerControl->forceFill(['busy_token' => $token, 'busy_run_id' => 1, 'busy_intent_id' => $p->operations()->whereNull('intent_id')->where('kind', 'finish_upload')->firstOrFail()->id, 'busy_since' => now()])->save();
    expect(fn () => closeSyntheticIncident($this))->toThrow(RuntimeException::class);
    expect($p->fresh()->preparation_status->value)->toBe('needs_review');
    Http::assertNothingSent();
});

test('future cleanup exempts only the verified closed run and fails closed after archive tampering', function () {
    closeSyntheticIncident($this);
    $p = RunFileSearch::query()->findOrFail(1);
    $pause = new ReflectionMethod(FileSearchAdmission::class, 'cleanupPauseAllows');
    $control = $p->providerControl;
    $checkpoint = ['pending_delete_intent_id' => null];
    expect($pause->invoke(app(FileSearchAdmission::class), $p, $control, $checkpoint, 'delete_store', 'fileSearchStores/next'))->toBeTrue();
    file_put_contents($this->dir.'/evidence-7.json', '{}');
    expect($pause->invoke(app(FileSearchAdmission::class), $p, $control, $checkpoint, 'delete_store', 'fileSearchStores/next'))->toBeFalse()
        ->and($this->service->verified($p))->toBeFalse();
    $project = $p->run->project;
    $exit = Artisan::call('file-search:trial-packet', ['project' => $project->id, '--owner' => $project->user_id,
        '--document' => AnalysisRunFixtures::ids($project), '--key' => (string) Str::uuid(), '--plan' => $this->dir.'/plan.json',
        '--out' => $this->dir.'/forbidden-packet.json', '--release-sha' => str_repeat('b', 40), '--fixture' => true]);
    expect($exit)->toBe(1)->and(Artisan::output())->toContain('previous_trial_not_closed')
        ->and(AnalysisRun::query()->count())->toBe(1);

    Http::assertNothingSent();
});

test('one-job document mode retains a fully authorized native daemon and no alternate gateway', function () {
    Storage::fake('local');
    [$auth] = FileSearchSignedFixture::issue($this->initialPacket['manifest']);
    app(FileSearchTrialWorker::class)->within($auth, 'stateoftheart-worker', function () {
        $worker = app(FileSearchTrialWorker::class);
        $args = $worker->daemonArguments(1, oneJob: true);
        expect($args['--max-jobs'])->toBe(1)->and($args['--stop-when-empty'])->toBeTrue()->and($args['connection'])->toBe('file_search_trial')
            ->and($args['--queue'])->toBe('file-search-trial-1')->and($args['--tries'])->toBe(1)
            ->and($args['--timeout'])->toBe(90)->and($args)->not->toHaveKey('--once');
        app(SystemdWorkerBoundary::class)->reset();
        expect($worker->daemonArguments(1))->not->toHaveKey('--max-jobs');
    });
    Http::assertNothingSent();
});

/** Exact run 2 topology, after the accredited run 1's 9 + 24 rows. */
function secondSyntheticIncident($test): RunFileSearch
{
    closeSyntheticIncident($test);
    $p1 = RunFileSearch::findOrFail(1);
    $project = $p1->run->project;
    $exit = Artisan::call('file-search:trial-packet', ['project' => $project->id, '--owner' => $project->user_id,
        '--document' => AnalysisRunFixtures::ids($project), '--key' => (string) Str::uuid(), '--plan' => $test->dir.'/plan.json',
        '--out' => $test->dir.'/second-packet.json', '--release-sha' => str_repeat('b', 40), '--fixture' => true]);
    test()->assertSame(0, $exit, Artisan::output());
    $packet = Packet::read($test->dir.'/second-packet.json');
    $run = AnalysisRun::findOrFail(2);
    $p = app(RequestFileSearchPreparation::class)->handle($project->user, $run);
    $p->forceFill(['preparation_status' => 'preparing', 'remote_store_name' => 'fileSearchStores/incident-two'])->save();
    $doc = $p->documents()->orderBy('run_document_id')->firstOrFail();
    expect($doc->run_document_id)->toBe(8);
    DB::transaction(function () use ($p, $doc) {
        $append = function ($kind, $state, $intent = null) use ($p, $doc) {
            $row = (new FileSearchOperation)->forceFill(['run_id' => 2, 'run_document_id' => $kind === 'create_store' ? null : $doc->run_document_id,
                'event_key' => (string) Str::uuid(), 'subject_key' => $kind === 'create_store' ? 'store' : 'document:'.$doc->run_document_id,
                'kind' => $kind, 'state' => $state, 'intent_id' => $intent?->id, 'request_fingerprint' => hash('sha256', 'run-2:'.$kind),
                'remote_store_name' => $p->remote_store_name, 'error_code' => $state === 'uncertain' ? 'document_outcome_unknown' : null]);
            $row->save();

            return $row;
        };
        $store = $append('create_store', 'prepared');
        $append('create_store', 'dispatched', $store);
        $append('create_store', 'confirmed', $store);
        $start = $append('start_upload', 'prepared');
        $finish = $append('finish_upload', 'prepared');
        $append('start_upload', 'dispatched', $start);
        $append('start_upload', 'confirmed', $start);
        $append('finish_upload', 'dispatched', $finish);
        $uncertain = $append('finish_upload', 'uncertain', $finish);
        expect($finish->id)->toBe(38)->and($uncertain->id)->toBe(42);
    });
    $doc->forceFill(['status' => 'uploading'])->save();
    $doc->forceFill(['status' => 'needs_review', 'error_code' => 'document_session_or_result_lost'])->save();
    $p->forceFill(['preparation_status' => 'needs_review', 'next_action_at' => null, 'error_code' => 'document_session_or_result_lost'])->save();
    $p->providerControl->forceFill(['pause_code' => 'store_uncertain', 'paused_until' => null])->save();
    $dir = $test->dir.'/run-2';
    mkdir($dir, 0700);
    $issued = new DateTimeImmutable('-16000 seconds');
    $packet['created_at'] = $issued->modify('-1 second')->format('Y-m-d\TH:i:s.u\Z');
    $packet['manifest']['issued_at'] = $issued->format('Y-m-d\TH:i:s.u\Z');
    $packet['manifest']['expires_at'] = $issued->modify('+15000 seconds')->format('Y-m-d\TH:i:s.u\Z');
    [$private, $public, $password] = F::keys();
    $payload = ['purpose' => 'file-search-fictitious-v1', 'manifest' => $packet['manifest']];
    openssl_sign(Packet::json($payload), $signature, openssl_pkey_get_private($private, $password), OPENSSL_ALGO_SHA256);
    $approved = Packet::json([...$payload, 'signature' => base64_encode($signature)]);
    file_put_contents($dir.'/packet.json', Packet::json($packet));
    file_put_contents($dir.'/approved.json', $approved);
    file_put_contents($dir.'/authority.pub', $public);
    $used = [];
    $journal = '';
    $roots = [34, 37, 38];
    for ($i = 0; $i <= 6; $i++) {
        if ($i % 2 === 1) {
            $used[$roots[intdiv($i, 2)]] = 'preparation';
        }
        $journal .= Packet::json(['authorization' => hash('sha256', $approved), 'sequence' => $i, 'phase' => 'preparation', 'used' => $used, 'last_end' => null])."\n";
    }
    file_put_contents($dir.'/state.jsonl', $journal);
    $r = [...$test->receipt, 'run' => 2, 'store' => $p->remote_store_name, 'document' => $p->remote_store_name.'/documents/incident-two',
        'display_name' => 'soa-'.$doc->correlation_key, 'authorization_sha256' => hash('sha256', $approved), 'journal_sha256' => hash('sha256', $journal),
        'operations_sha256' => $test->service->inspect(2)['operations_sha256'], 'steps' => []];
    foreach ($test->receipt['steps'] as $i => $step) {
        $body = json_decode(file_get_contents($test->dir.'/evidence-'.$i.'.json'), true);
        if ($i === 0) {
            $body['name'] = $r['store'];
        }
        if (in_array($i, [1, 2], true)) {
            $remote = ['name' => $r['document'], 'displayName' => $r['display_name'], 'sizeBytes' => (string) $r['size_bytes'], 'mimeType' => 'application/pdf', 'state' => 'STATE_ACTIVE'];
            $body = $i === 1 ? ['documents' => [$remote]] : $remote;
        }
        $bytes = Packet::json($body);
        file_put_contents($dir.'/evidence-'.$i.'.json', $bytes);
        $r['steps'][] = [...$step, 'resource' => in_array($i, [2, 3, 4], true) ? $r['document'] : $r['store'],
            'evidence_sha256' => hash('sha256', $bytes), 'documents' => $i === 1 ? [$r['document']] : []];
    }
    file_put_contents($dir.'/closure.json', Packet::json($r));

    return $p;
}

function closeSecondSyntheticIncident($test): void
{
    $sha = hash_file('sha256', $test->dir.'/run-2/closure.json');
    $test->service->close($sha, 'CLOSE-RUN-2:'.$sha, 2);
}

test('second incident reuses verified first closure preserves both histories and accounts all shared capacity', function () {
    $p = secondSyntheticIncident($this);
    $rows = FileSearchOperation::orderBy('id')->get()->map->getRawOriginal()->all();
    $journal = file_get_contents($this->dir.'/run-2/state.jsonl');
    // Offline helper consumes only synthetic captures; it cannot perform HTTP or open Laravel.
    $dir = $this->dir.'/run-2';
    $originalReceipt = json_decode(file_get_contents($dir.'/closure.json'), true);
    file_put_contents($dir.'/inspect.json', Packet::json($this->service->inspect(2)));
    foreach ($originalReceipt['steps'] as $i => $step) {
        file_put_contents($dir.'/http-'.$i.'.json', Packet::json(['status' => $step['status'], 'at' => $step['at']]));
    }
    $helper = fn ($mode, ...$args) => new Process([PHP_BINARY, base_path('ops/run-two-incident.php'), $mode, $dir, ...$args]);
    foreach (['store', 'identify', 'verify-document', 'verify-absence'] as $mode) {
        $process = $helper($mode);
        $process->mustRun();
        expect($process->getOutput())->not->toBeEmpty();
    }
    $inventory = file_get_contents($dir.'/evidence-1.json');
    $bad = json_decode($inventory, true);
    $bad['documents'][] = $bad['documents'][0];
    file_put_contents($dir.'/evidence-1.json', Packet::json($bad));
    expect($helper('identify')->run())->toBe(1);
    file_put_contents($dir.'/evidence-1.json', $inventory);
    $pending = json_decode($inventory, true);
    $pending['documents'][0]['state'] = 'STATE_PENDING';
    file_put_contents($dir.'/evidence-1.json', Packet::json($pending));
    expect($helper('identify')->run())->toBe(0); // Permit the complementary diagnostic GET.
    expect($helper('verify-document')->run())->toBe(1); // Preserve the ACTIVE deletion barrier.
    file_put_contents($dir.'/evidence-1.json', $inventory);
    $empty = file_get_contents($dir.'/evidence-5.json');
    file_put_contents($dir.'/evidence-5.json', Packet::json(['documents' => null]));
    expect($helper('verify-absence')->run())->toBe(1);
    file_put_contents($dir.'/evidence-5.json', $empty);
    // An existing receipt is never overwritten.
    expect($helper('receipt', 'synthetic_admin')->run())->toBe(1);
    unlink($dir.'/closure.json');
    $process = $helper('receipt', 'synthetic_admin');
    $process->mustRun();
    expect(trim($process->getOutput()))->toBe(hash_file('sha256', $dir.'/closure.json'))
        ->and(json_decode(file_get_contents($dir.'/closure.json'), true))->toBe($originalReceipt);
    $before = $this->service->inspect(2);
    expect($before['capacity']['counted_roots'])->toBe(14)->and($before['capacity']['ordinary_remaining_after_import'])->toBe(64)
        ->and($before['remote_operation_name'])->toBeNull();
    $this->artisan('file-search:close-run-two', ['--inspect' => true])->assertSuccessful();
    closeSecondSyntheticIncident($this);
    closeSecondSyntheticIncident($this);
    $p->refresh(); // Re-read the provider control cleared by the closure transaction.
    expect($this->service->verified($p->fresh()))->toBeTrue()->and($this->service->verified(RunFileSearch::findOrFail(1)))->toBeTrue()
        ->and(FileSearchOperation::where('id', '<=', 42)->orderBy('id')->get()->map->getRawOriginal()->all())->toBe($rows)
        ->and($p->operations()->count())->toBe(33)->and(FileSearchOperation::count())->toBe(66)
        ->and($p->fresh()->cleanup_status->value)->toBe('not_requested')->and($p->fresh()->cleaned_at)->toBeNull()
        ->and($p->fresh()->run->status)->toBe(AnalysisRunStatus::Cancelled)
        ->and(file_get_contents($this->dir.'/run-2/state.jsonl'))->toBe($journal);
    $inspection = $this->service->inspect(2);
    expect($inspection['run_status'])->toBe('cancelled')->and($inspection['cleanup_status'])->toBe('not_requested')
        ->and($inspection['cleaned_at'])->toBeNull()->and($inspection['provider_pause_code'])->toBeNull()
        ->and($inspection['lease_active'])->toBeFalse()->and($inspection['provider_busy'])->toBeFalse()->and($inspection['queued_jobs'])->toBe(0);
    $report = $inspection['capacity'];
    expect($report['counted_roots'])->toBe(22)->and($report['unresolved_roots'])->toBe(2)
        ->and($report['ordinary_remaining'])->toBe(64)->and($report['shared_remaining_after_import'])->toBe(104);
    $capacity = new ReflectionMethod(FileSearchAdmission::class, 'capacity');
    $capacity->invoke(app(FileSearchAdmission::class), $p->providerControl, 3, CarbonImmutable::now(), $p->execution_policy_snapshot, 64);
    expect(fn () => $capacity->invoke(app(FileSearchAdmission::class), $p->providerControl, 3, CarbonImmutable::now(), $p->execution_policy_snapshot, 65))
        ->toThrow(FileSearchCoordinationException::class);
    // Age resolved observations only: neither original uncertain root is refunded.
    $later = CarbonImmutable::now()->addSeconds(15001);
    $capacity->invoke(app(FileSearchAdmission::class), $p->providerControl, 3, $later, $p->execution_policy_snapshot, 84);
    expect(fn () => $capacity->invoke(app(FileSearchAdmission::class), $p->providerControl, 3, $later, $p->execution_policy_snapshot, 85))
        ->toThrow(FileSearchCoordinationException::class);
    $project = $p->run->project;
    $exit = Artisan::call('file-search:trial-packet', ['project' => $project->id, '--owner' => $project->user_id,
        '--document' => AnalysisRunFixtures::ids($project), '--key' => (string) Str::uuid(), '--plan' => $this->dir.'/plan.json',
        '--out' => $this->dir.'/third-packet.json', '--release-sha' => str_repeat('c', 40), '--fixture' => true]);
    test()->assertSame(0, $exit, Artisan::output());
    $pause = new ReflectionMethod(FileSearchAdmission::class, 'cleanupPauseAllows');
    expect($pause->invoke(app(FileSearchAdmission::class), $p, $p->providerControl, ['pending_delete_intent_id' => null], 'delete_store', 'fileSearchStores/next'))->toBeTrue();
    file_put_contents($this->dir.'/run-2/evidence-7.json', '{}');
    expect($this->service->verified($p->fresh()))->toBeFalse()->and($this->service->verified(RunFileSearch::findOrFail(1)))->toBeTrue()
        ->and($pause->invoke(app(FileSearchAdmission::class), $p, $p->providerControl, ['pending_delete_intent_id' => null], 'delete_store', 'fileSearchStores/next'))->toBeFalse();
    Http::assertNothingSent();
});

test('second incident rejects cross-run receipts altered archive signature history journal and unapproved incidents', function () {
    $p = secondSyntheticIncident($this);
    $dir = $this->dir.'/run-2';
    foreach (['approved.json', 'evidence-7.json', 'state.jsonl'] as $name) {
        $bytes = file_get_contents($dir.'/'.$name);
        file_put_contents($dir.'/'.$name, '{}');
        expect(fn () => closeSecondSyntheticIncident($this))->toThrow(RuntimeException::class);
        file_put_contents($dir.'/'.$name, $bytes);
    }
    $bytes = file_get_contents($dir.'/closure.json');
    foreach ([1 => ['documents' => null], 5 => ['documents' => null], 2 => ['state' => 'STATE_PENDING']] as $i => $changes) {
        $original = file_get_contents($dir.'/evidence-'.$i.'.json');
        $body = Packet::json(array_replace(json_decode($original, true), $changes));
        file_put_contents($dir.'/evidence-'.$i.'.json', $body);
        $r = json_decode($bytes, true);
        $r['steps'][$i]['evidence_sha256'] = hash('sha256', $body);
        file_put_contents($dir.'/closure.json', Packet::json($r));
        expect(fn () => closeSecondSyntheticIncident($this))->toThrow(RuntimeException::class);
        file_put_contents($dir.'/evidence-'.$i.'.json', $original);
    }
    file_put_contents($dir.'/closure.json', $bytes);
    foreach (['run' => 1, 'operations_sha256' => str_repeat('a', 64), 'store' => 'fileSearchStores/foreign'] as $field => $bad) {
        $r = json_decode($bytes, true);
        $r[$field] = $bad;
        file_put_contents($dir.'/closure.json', Packet::json($r));
        expect(fn () => closeSecondSyntheticIncident($this))->toThrow(RuntimeException::class);
    }
    file_put_contents($dir.'/closure.json', $bytes);
    $archive = file_get_contents($this->dir.'/evidence-7.json');
    file_put_contents($this->dir.'/evidence-7.json', '{}');
    expect(fn () => closeSecondSyntheticIncident($this))->toThrow(RuntimeException::class);
    file_put_contents($this->dir.'/evidence-7.json', $archive);
    expect(fn () => $this->service->inspect(3))->toThrow(RuntimeException::class);
    $sha = hash_file('sha256', $dir.'/closure.json');
    expect(fn () => $this->service->close($sha, 'CLOSE-RUN-1:'.$sha, 2))->toThrow(RuntimeException::class);
    expect($p->fresh()->preparation_status->value)->toBe('needs_review')->and($p->operations()->count())->toBe(9);
    Http::assertNothingSent();
});

function runThreeFixture($test): array
{
    closeSyntheticIncident($test);
    DB::statement("SELECT setval(pg_get_serial_sequence('analysis_runs','id'),2,true)");
    $project = AnalysisRunFixtures::project(7);
    $plan = F::plan((int) $project->documents()->sum('size'));
    file_put_contents($test->dir.'/plan.json', Packet::json($plan));
    $dir = $test->dir.'/run-3';
    mkdir($dir);
    $exit = Artisan::call('file-search:trial-packet', ['project' => $project->id, '--owner' => $project->user_id,
        '--document' => AnalysisRunFixtures::ids($project), '--key' => (string) Str::uuid(), '--plan' => $test->dir.'/plan.json',
        '--out' => $dir.'/packet.json', '--release-sha' => RunThreeClosureEvidence::SOURCE, '--fixture' => true]);
    $test->assertSame(0, $exit, Artisan::output());
    $packet = Packet::read($dir.'/packet.json');
    $issued = new DateTimeImmutable('-17000 seconds');
    $packet['created_at'] = $issued->modify('-1 second')->format('Y-m-d\TH:i:s.u\Z');
    $packet['manifest']['issued_at'] = $issued->format('Y-m-d\TH:i:s.u\Z');
    $packet['manifest']['expires_at'] = $issued->modify('+15000 seconds')->format('Y-m-d\TH:i:s.u\Z');
    [$private, $public, $password] = F::keys();
    $payload = ['purpose' => 'file-search-fictitious-v1', 'manifest' => $packet['manifest']];
    openssl_sign(Packet::json($payload), $signature, openssl_pkey_get_private($private, $password), OPENSSL_ALGO_SHA256);
    $envelope = [...$payload, 'signature' => base64_encode($signature)];
    file_put_contents($dir.'/packet.json', Packet::json($packet));
    file_put_contents($dir.'/approved.json', Packet::json($envelope));
    file_put_contents($dir.'/authority.pub', $public);
    $auth = hash('sha256', Packet::json($envelope));
    $run = AnalysisRun::query()->findOrFail(3);
    config(['file_search.provider_project_key' => $plan['provider_project_key'], 'file_search.operational_policy' => $plan['policy']]);
    $p = app(RequestFileSearchPreparation::class)->handle($project->user, $run);
    $p->forceFill(['preparation_status' => 'preparing', 'remote_store_name' => 'fileSearchStores/three'])->save();
    $documents = $p->documents()->orderBy('run_document_id')->get();
    foreach ($documents as $i => $d) {
        // Historical fixture seed; product transition guards remain unchanged.
        DB::table('run_file_search_documents')->where('run_document_id', $d->run_document_id)->update(['status' => 'active', 'remote_store_name' => $p->remote_store_name,
            'remote_document_name' => $p->remote_store_name.'/documents/doc-'.$i,
            'remote_operation_name' => $p->remote_store_name.'/upload/operations/op-'.$i,
            'provider_state' => 'STATE_ACTIVE', 'active_at' => DB::raw('clock_timestamp()'), 'updated_at' => DB::raw('clock_timestamp()')]);
    }
    DB::table('run_file_search')->where('run_id', 3)->update(['preparation_status' => 'ready', 'ready_at' => DB::raw('clock_timestamp()'), 'updated_at' => DB::raw('clock_timestamp()')]);
    $p->refresh();
    $aEvidence = ['cut' => 'A', 'manifest' => $packet['manifest'], 'store' => $p->remote_store_name, 'authorization_sha256' => $auth];
    $cut = Packet::json(['sha256' => hash('sha256', Packet::json($aEvidence)), 'evidence' => $aEvidence]);
    Storage::disk('local')->put('private/file-search-trials/3/cut-A.json', $cut);
    file_put_contents($dir.'/cut-A.json', $cut);
    // Already due, but never before the preparation request; no timezone-less Carbon binding.
    DB::table('run_file_search')->where('run_id', 3)->update(['preparation_status' => 'cancelled', 'cleanup_status' => 'running', 'next_action_at' => DB::raw('requested_at')]);
    expect(DB::table('run_file_search')->where('run_id', 3)
        ->selectRaw('next_action_at >= requested_at AND next_action_at <= clock_timestamp() AS valid_due')->value('valid_due'))->toBeTrue();
    DB::table('run_file_search_documents')->where('run_document_id', $documents->first()->run_document_id)->update(['status' => 'deleted', 'deleted_at' => DB::raw('clock_timestamp()'), 'updated_at' => DB::raw('clock_timestamp()')]);
    DB::beginTransaction();
    $used = [];
    foreach (['create_store', 'get_document', 'delete_document', 'get_document'] as $i => $kind) {
        $documentId = $i === 0 ? null : $documents->first()->run_document_id;
        $base = ['run_id' => 3, 'run_document_id' => $documentId, 'subject_key' => $documentId === null ? 'store' : 'document:'.$documentId,
            'kind' => $kind, 'remote_store_name' => $p->remote_store_name, 'request_fingerprint' => hash('sha256', 'run3-original-'.$i)];
        $root = (new FileSearchOperation)->forceFill([...$base, 'event_key' => (string) Str::uuid(), 'state' => 'prepared']);
        $root->save();
        foreach (['dispatched', 'confirmed'] as $state) {
            (new FileSearchOperation)->forceFill([...$base, 'event_key' => (string) Str::uuid(), 'state' => $state, 'intent_id' => $root->id,
                'http_status' => $state === 'confirmed' ? ($i === 3 ? 404 : 200) : null])->save();
        }
        if ($i === 0) {
            $preparationRootId = $root->id;
        }
        $used[$root->id] = $i === 0 ? 'preparation' : 'cleanup';
    }
    // Authentic new evidence: one cleanup root has no terminal observation. Preserve it.
    $pending = (new FileSearchOperation)->forceFill(['run_id' => 3, 'run_document_id' => $documents[1]->run_document_id,
        'subject_key' => 'document:'.$documents[1]->run_document_id, 'kind' => 'delete_document', 'state' => 'prepared',
        'event_key' => (string) Str::uuid(), 'remote_store_name' => $p->remote_store_name,
        'remote_resource_name' => $documents[1]->fresh()->remote_document_name, 'request_fingerprint' => hash('sha256', 'unresolved-run3')]);
    $pending->save();
    (new FileSearchOperation)->forceFill([...array_diff_key($pending->getAttributes(), ['id' => true]), 'event_key' => (string) Str::uuid(),
        'intent_id' => $pending->id, 'state' => 'dispatched'])->save();
    $used[$pending->id] = 'cleanup';
    DB::commit();
    $aEvidence['journal'] = [['id' => $preparationRootId]];
    $aEvidence['used'] = [$preparationRootId => 'preparation'];
    $cut = Packet::json(['sha256' => hash('sha256', Packet::json($aEvidence)), 'evidence' => $aEvidence]);
    Storage::disk('local')->put('private/file-search-trials/3/cut-A.json', $cut);
    file_put_contents($dir.'/cut-A.json', $cut);
    // Scientific charge is bound to its actual synthetic stage after creation below.
    $journal = Packet::json(['authorization' => $auth, 'sequence' => 0, 'phase' => 'preparation', 'used' => [], 'last_end' => null])."\n"
        .Packet::json(['authorization' => $auth, 'sequence' => 1, 'phase' => 'cleanup_only', 'used' => $used, 'last_end' => null])."\n";
    file_put_contents($dir.'/state.jsonl', $journal);
    $run->transitionTo(AnalysisRunStatus::Failed, 'sensitive_payload_rejected');
    $run->save();
    $snapshot = [...ScientificProfile::providerSnapshot(7, 'http_fake'), 'authorization_ref' => $auth];
    $science = (new RunScientificProcessing)->forceFill(['run_id' => 3, 'requested_by_user_id' => $project->user_id,
        'snapshot' => $snapshot, 'fingerprint' => hash('sha256', Packet::json($snapshot)), 'status' => 'failed',
        'requests_reserved' => 1, 'output_tokens_reserved' => 2048, 'generation' => 2, 'input_bytes' => 965,
        'error_code' => 'sensitive_payload_rejected']);
    $science->save();
    foreach (range(1, 19) as $i) {
        (new RunStage)->forceFill(['run_id' => 3, 'run_document_id' => $i <= 14 ? $documents[intdiv($i - 1, 2)]->run_document_id : null,
            'stage' => $i <= 14 ? ($i % 2 ? 'F2.4' : 'P1') : ['P2', 'P3', 'P4', 'P5', 'P6'][$i - 15],
            'position' => $i, 'state' => $i === 1 ? 'failed' : 'pending', 'http_status' => $i === 1 ? 200 : null,
            'deliveries' => $i === 1 ? 1 : 0, 'request_sha256' => $i === 1 ? hash('sha256', '{}') : null, 'error_code' => $i === 1 ? 'sensitive_payload_rejected' : null])->save();
    }
    $failedStage = RunStage::where('run_id', 3)->where('state', 'failed')->firstOrFail();
    $used['science:'.$failedStage->id] = ['request_sha256' => $failedStage->request_sha256, 'generation' => 2, 'lease_token' => (string) Str::uuid(), 'operator' => $packet['manifest']['operator']];
    $journal = Packet::json(['authorization' => $auth, 'sequence' => 0, 'phase' => 'preparation', 'used' => [], 'last_end' => null])."\n"
        .Packet::json(['authorization' => $auth, 'sequence' => 1, 'phase' => 'cleanup_only', 'used' => $used, 'last_end' => null])."\n";
    file_put_contents($dir.'/state.jsonl', $journal);
    $inspect = RunThreeClosureEvidence::inspect($p->fresh());
    file_put_contents($dir.'/inspect.json', Packet::json($inspect));
    $start = new DateTimeImmutable('-1000 seconds');
    // Make the synthetic observation precede this retrospective administrative session.
    $inspect['observed_at'] = $start->modify('-1 second')->format('c');
    file_put_contents($dir.'/inspect.json', Packet::json($inspect));
    $approval = ['run' => 3, 'snapshot_sha256' => hash('sha256', Packet::json($inspect)), 'actor' => 'synthetic_admin',
        'max_requests' => 26, 'issued_at' => $start->format('c'), 'expires_at' => $start->modify('+1800 seconds')->format('c'),
        'consent' => 'DELETE-RUN-3:'.hash('sha256', Packet::json($inspect)).':26'];
    file_put_contents($dir.'/authorization.json', Packet::json($approval));
    $receipt = ['version' => 1, 'run' => 3, 'snapshot_sha256' => hash('sha256', Packet::json($inspect)),
        'journal_sha256' => hash('sha256', $journal), 'authorization_sha256' => hash('sha256', Packet::json($approval)), 'steps' => []];
    $send = function ($kind, $resource, $statuses) use (&$receipt, $inspect, $start, $dir): array {
        $i = count($receipt['steps']);
        $status = $statuses[0];
        $body = [];
        $live = array_values(array_filter($inspect['documents'], fn ($d) => $d['status'] !== 'deleted'));
        $remote = fn ($d) => ['name' => $d['name'], 'displayName' => $d['display_name'], 'sizeBytes' => (string) $d['size_bytes'], 'mimeType' => 'application/pdf', 'state' => 'STATE_ACTIVE'];
        if ($kind === 'LIST') {
            $body = ['documents' => $i === 1 ? array_map($remote, $live) : []];
        } elseif ($kind === 'GET' && $resource === $inspect['store'] && $i === 0) {
            $body = ['name' => $resource];
        } elseif ($kind === 'GET' && $resource !== $inspect['store'] && ! ($statuses === [404])) {
            $document = collect($inspect['documents'])->firstWhere('name', $resource);
            $status = $document['status'] === 'deleted' ? 404 : 200;
            $body = $status === 200 ? $remote($document) : [];
        }
        if ($statuses === [404]) {
            $status = 404;
        }
        if ($status === 404) {
            $body = ['error' => ['code' => 404, 'status' => 'NOT_FOUND']];
        }
        $at = $start->modify('+'.($i * 21).' seconds')->format('c');
        $attempt = ['index' => $i, 'kind' => $kind, 'resource' => $resource, 'at' => $at];
        $step = ['kind' => $kind, 'resource' => $resource, 'status' => $status, 'at' => $at, 'ended_at' => $at,
            'response_sha256' => hash('sha256', Packet::json($body)), 'response_bytes' => strlen(Packet::json($body)),
            'evidence_sha256' => hash('sha256', Packet::json($body))];
        foreach (['attempt' => $attempt, 'http' => $step, 'result' => array_diff_key($step, ['evidence_sha256' => true]), 'evidence' => $body] as $prefix => $data) {
            file_put_contents($dir.'/'.$prefix.'-'.$i.'.json', Packet::json($data));
        }
        $receipt['steps'][] = $step;

        return ['status' => $status, 'body' => $body];
    };
    RunThreeClosureEvidence::walk($inspect, $send);
    file_put_contents($dir.'/closure.json', Packet::json($receipt));

    return [$p->fresh(), $receipt, $dir];
}

test('run3 expired partial cleanup closes with all original rows science A and diary unchanged and new requests charged', function () {
    Storage::fake('scientific_products');
    Storage::fake('local');
    [$p, $receipt, $dir] = runThreeFixture($this);
    $before = RunThreeClosureEvidence::inspect($p)['canonical'];
    $originalPreparation = $p->getRawOriginal();
    $journal = file_get_contents($dir.'/state.jsonl');
    $headroom = RunThreeClosureEvidence::inspect($p)['shared_remaining'];
    DB::table('file_search_provider_controls')->where('provider_project_key', $p->provider_project_key)
        ->update(['next_request_at' => DB::raw("clock_timestamp()+interval '120 seconds'")]);
    $priorPacing = $p->providerControl()->firstOrFail()->getRawOriginal('next_request_at');
    $sha = hash_file('sha256', $dir.'/closure.json');
    $this->service->close($sha, 'CLOSE-RUN-3:'.$sha, 3);
    $after = RunThreeClosureEvidence::inspect($p->fresh());
    expect($p->providerControl()->firstOrFail()->getRawOriginal('next_request_at'))->toBe($priorPacing);
    expect($after['shared_remaining'])->toBe($headroom - 24)
        ->and($after['historical_unresolved'])->toHaveCount(1)
        ->and($after['historical_unresolved'][0]['last_state'])->toBe('dispatched');
    expect(array_diff_key($p->fresh()->getRawOriginal(), ['error_code' => true]))
        ->toBe(array_diff_key($originalPreparation, ['error_code' => true]));
    expect($p->fresh()->error_code)->toBe(ClosureService::CLOSED_THREE)
        ->and($this->service->verified($p->fresh()))->toBeTrue()
        ->and(RunThreeClosureEvidence::inspect($p->fresh())['canonical'])->toBe($before)
        ->and(file_get_contents($dir.'/state.jsonl'))->toBe($journal)
        ->and($p->fresh()->cleanup_status->value)->toBe('running')->and($p->fresh()->cleaned_at)->toBeNull()
        ->and($p->fresh()->run->status->value)->toBe('failed')
        ->and(count($receipt['steps']))->toBe(24)
        ->and($p->operations()->count())->toBe($before['operation_rows'] + 72);
    $this->service->close($sha, 'CLOSE-RUN-3:'.$sha, 3);
    expect($p->operations()->count())->toBe($before['operation_rows'] + 72);
    file_put_contents($dir.'/evidence-23.json', '{}');
    expect($this->service->verified($p->fresh()))->toBeFalse();
    Http::assertNothingSent();
});

test('run3 rejects incomplete changed contradictory or overbudget administrative evidence without mutation', function (string $fault) {
    Storage::fake('scientific_products');
    Storage::fake('local');
    [$p, $receipt, $dir] = runThreeFixture($this);
    $original = $p->getRawOriginal();
    if ($fault === 'history') {
        DB::table('file_search_operations')->where('run_id', 3)->whereNull('intent_id')->update(['error_code' => 'synthetic_changed']);
    } elseif ($fault === 'science') {
        RunScientificProcessing::where('run_id', 3)->update(['input_bytes' => 966]);
    } elseif ($fault === 'journal') {
        file_put_contents($dir.'/state.jsonl', "\n", FILE_APPEND);
    } elseif ($fault === 'A') {
        file_put_contents($dir.'/cut-A.json', '{}');
    } elseif ($fault === 'evidence') {
        file_put_contents($dir.'/evidence-23.json', '{}');
    } elseif ($fault === 'budget') {
        $approval = json_decode(file_get_contents($dir.'/authorization.json'), true);
        $approval['max_requests'] = 1;
        $approval['consent'] = 'DELETE-RUN-3:'.$approval['snapshot_sha256'].':1';
        file_put_contents($dir.'/authorization.json', Packet::json($approval));
        $receipt['authorization_sha256'] = hash_file('sha256', $dir.'/authorization.json');
        file_put_contents($dir.'/closure.json', Packet::json($receipt));
    } else {
        $receipt['steps'][0]['status'] = $fault === 'status' ? 403 : 200;
        if ($fault === 'missing') {
            array_pop($receipt['steps']);
        }
        if ($fault === 'foreign') {
            $receipt['steps'][0]['resource'] = 'fileSearchStores/foreign';
        }
        if ($fault === 'pacing') {
            $receipt['steps'][1]['at'] = $receipt['steps'][0]['at'];
        }
        file_put_contents($dir.'/closure.json', Packet::json($receipt));
    }
    $sha = hash_file('sha256', $dir.'/closure.json');
    expect(fn () => $this->service->close($sha, 'CLOSE-RUN-3:'.$sha, 3))->toThrow(RuntimeException::class);
    expect($p->fresh()->getRawOriginal())->toBe($original);
    Http::assertNothingSent();
})->with(['history', 'science', 'journal', 'A', 'evidence', 'budget', 'status', 'missing', 'foreign', 'pacing']);

test('verified run3 archive permits a fresh signed web request and tampering blocks admission without replay', function () {
    Storage::fake('scientific_products');
    Storage::fake('local');
    [$p, , $dir] = runThreeFixture($this);
    $sha = hash_file('sha256', $dir.'/closure.json');
    $this->service->close($sha, 'CLOSE-RUN-3:'.$sha, 3);
    $project = $p->run->project;
    $next = $this->dir.'/next-packet.json';
    $this->assertSame(0, Artisan::call('file-search:trial-packet', ['project' => $project->id, '--owner' => $project->user_id,
        '--document' => AnalysisRunFixtures::ids($project), '--key' => (string) Str::uuid(), '--plan' => $this->dir.'/plan.json',
        '--out' => $next, '--release-sha' => str_repeat('b', 40), '--fixture' => true]), Artisan::output());
    $packet = Packet::read($next);
    [$private, $public, $password] = F::keys();
    $envelope = Packet::sign($packet, $private, $password, $public, F::approval($packet), true);
    $web = $this->dir.'/web-next';
    mkdir($web);
    $auth = hash('sha256', Packet::json($envelope));
    foreach (['packet.json' => Packet::json($packet), 'approved.json' => Packet::json($envelope),
        'approved.sha256' => $auth, 'authority.pub' => $public, 'web-start.json' => Packet::json(['version' => 1,
            'enabled' => true, 'release_sha' => str_repeat('b', 40), 'run_id' => $packet['manifest']['run_id'], 'authorization_sha256' => $auth])] as $name => $bytes) {
        file_put_contents($web.'/'.$name, $bytes);
    }
    app()->instance(WebAnalysisApproval::class,
        WebAnalysisApproval::forTesting($web, hash('sha256', $public)));
    SupervisedTrialRuntime::closeDefaults();
    Bus::fake(); // Ignore fixture setup; the web request itself must dispatch nothing.
    $action = app(RequestAuthorizedWebAnalysis::class);
    $proof = file_get_contents($dir.'/evidence-23.json');
    $before = AnalysisRun::count();
    file_put_contents($dir.'/evidence-23.json', '{}');
    expect(fn () => $action->handle($project->user, $project, AnalysisRunFixtures::ids($project)))
        ->toThrow(RuntimeException::class, 'web_analysis_unavailable');
    expect(AnalysisRun::count())->toBe($before);
    file_put_contents($dir.'/evidence-23.json', $proof);
    $started = $action->handle($project->user, $project, AnalysisRunFixtures::ids($project));
    expect($started->id)->toBe($packet['manifest']['run_id'])->not->toBe(3)
        ->and($started->fresh()->web_requested_at)->not->toBeNull()
        ->and($started->fileSearch)->toBeNull();
    // An already accepted durable click remains idempotent under the existing web contract.
    expect($action->handle($project->user, $project, AnalysisRunFixtures::ids($project))->id)->toBe($started->id);
    Bus::assertNothingDispatched();
    expect($p->fresh()->run->status->value)->toBe('failed');
    Http::assertNothingSent();
});
