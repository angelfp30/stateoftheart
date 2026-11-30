<?php

use App\Actions\RequestFileSearchPreparation;
use App\Enums\AnalysisRunStatus;
use App\Models\AnalysisRun;
use App\Models\FileSearchOperation;
use App\Models\RunFileSearch;
use App\Models\RunScientificProcessing;
use App\Services\Analysis\ScientificProfile;
use App\Services\FileSearch\FileSearchAdmission;
use App\Services\FileSearch\FileSearchCoordinationException;
use App\Services\FileSearch\FileSearchTrialWorker;
use App\Services\FileSearch\RunOneAdministrativeClosure as ClosureService;
use App\Services\Operations\SupervisedTrialPacket as Packet;
use App\Services\Operations\SystemdWorkerBoundary;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\AnalysisRunFixtures;
use Tests\Support\FileSearchSignedFixture;
use Tests\Support\SupervisedTrialFixtures as F;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(DatabaseMigrations::class);

beforeEach(function () {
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
    foreach (glob($this->dir.'/*') ?: [] as $file) {
        unlink($file);
    } rmdir($this->dir);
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
