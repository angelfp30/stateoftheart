<?php

use App\Actions\RequestAuthorizedWebAnalysis;
use App\Enums\AnalysisRunStatus;
use App\Jobs\AdvanceFileSearchPreparation;
use App\Models\AnalysisRun;
use App\Models\RunScientificProcessing;
use App\Models\User;
use App\Services\FileSearch\FileSearchDocumentClock;
use App\Services\FileSearch\FileSearchTrialWorker;
use App\Services\FileSearch\LocalPreparationWork;
use App\Services\Operations\SupervisedTrialPacket as Packet;
use App\Services\Operations\SupervisedTrialRuntime;
use App\Services\Operations\SystemdWorkerBoundary;
use App\Services\Operations\WebAnalysisApproval;
use App\Services\Operations\WebAnalysisExecution;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\Process\Process;
use Tests\Support\AnalysisRunFixtures;
use Tests\Support\FileSearchSignedFixture;
use Tests\Support\FileSearchTrialFakeProvider;
use Tests\Support\ScientificFixtures;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(DatabaseMigrations::class);

require_once __DIR__.'/../Support/integrated_trial_fixtures.php';

beforeEach(function () {
    $this->withoutVite();
    integratedConfigure();
    [$run, , , $m] = integratedInput();
    $issued = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $m['issued_at'] = $issued->format('Y-m-d\TH:i:s.u\Z');
    $m['expires_at'] = $issued->modify('+15000 seconds')->format('Y-m-d\TH:i:s.u\Z');
    $clock = app(FileSearchDocumentClock::class);
    $clock->base = CarbonImmutable::instance($issued);
    $clock->elapsed = 0;
    $clock->now();
    [$auth, $prefix, $public, $hash] = FileSearchSignedFixture::issue($m);
    $dir = storage_path('app/private/web-fixture-'.Str::uuid());
    mkdir($dir, 0700, true);
    $input = ['fingerprint_version' => 1, 'project_id' => $run->project_id, 'topic' => $run->topic_snapshot,
        'configuration' => $run->configuration_snapshot, 'documents' => $run->runDocuments()->get()->map(fn ($d) => $d->only([
            'project_id', 'document_id', 'sha256_snapshot', 'original_name_snapshot', 'size_snapshot', 'mime_snapshot', 'position']))->all()];
    $packet = ['format' => 'supervised-trial-packet-v1', 'release_sha' => str_repeat('a', 40),
        'created_at' => $run->created_at->utc()->format('Y-m-d\TH:i:s.u\Z'), 'input' => $input, 'manifest' => $m];
    file_put_contents($dir.'/packet.json', Packet::json($packet));
    copy($prefix.'.json', $dir.'/approved.json');
    file_put_contents($dir.'/authority.pub', $public);
    file_put_contents($dir.'/approved.sha256', $hash);
    file_put_contents($dir.'/web-start.json', Packet::json(['version' => 1, 'enabled' => true, 'release_sha' => str_repeat('a', 40),
        'run_id' => $run->id, 'authorization_sha256' => $hash]));
    app()->instance(WebAnalysisApproval::class, WebAnalysisApproval::forTesting($dir, hash('sha256', $public)));
    $this->run = $run;
    $this->auth = $auth;
    $this->ledger = $prefix.'.jsonl';
    $this->hash = $hash;
    $this->dir = $dir;
    $this->manifest = $m;
    SupervisedTrialRuntime::closeDefaults();
});

afterEach(function () {
    Date::setTestNow(null);
});

test('web starts the exact authorized corpus durably and repeated clicks do not create runs jobs or transport', function () {
    $run = $this->run;
    $project = $run->project;
    $input = ['documents' => AnalysisRunFixtures::ids($project), 'idempotency_key' => (string) Str::uuid()];
    $this->actingAs($project->user)->get(route('projects.show', $project))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('analysisAvailable', true)->where('authorizedAnalysis.id', $run->id));
    $url = route('projects.analyses.store', $project);
    $this->post($url, $input)->assertSessionHasNoErrors()->assertRedirect(route('projects.analyses.show', [$project, $run]));
    $first = $run->fresh()->getAttribute('web_requested_at');
    $this->post($url, [...$input, 'idempotency_key' => (string) Str::uuid()])->assertSessionHasNoErrors();
    expect(AnalysisRun::count())->toBe(1)->and($run->fresh()->getAttribute('web_authorization_sha256'))->toBe($this->hash)
        ->and($run->fresh()->getAttribute('web_requested_at')->equalTo($first))->toBeTrue()
        ->and($run->fresh()->fileSearch)->toBeNull()->and(RunScientificProcessing::count())->toBe(0)
        ->and(config('file_search.allow_real'))->toBeFalse()->and(config('gemini.api_key'))->toBe('');
    Bus::assertNothingDispatched();
    Http::assertNothingSent();
    $this->get(route('projects.analyses.show', [$project, $run]))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('canStart', false)->where('analysis.id', $run->id)->has('analysis.web_requested_at'));
});

test('web cannot use another owner project selection missing approval or insecure permission', function (string $case) {
    $run = $this->run;
    $project = $run->project;
    $ids = AnalysisRunFixtures::ids($project);
    $this->actingAs($case === 'owner' ? User::factory()->create() : $project->user);
    match ($case) {
        'missing' => unlink($this->dir.'/approved.json'),
        'disabled' => file_put_contents($this->dir.'/web-start.json', '{}'),
        'signature' => file_put_contents($this->dir.'/approved.json', '{}'),
        'selection' => $ids = array_slice($ids, 0, 4),
        'invalid' => $project->documents()->first()->forceFill(['status' => 'deleting'])->save(),
        default => null,
    };
    $response = $this->post(route('projects.analyses.store', $project), ['documents' => $ids, 'idempotency_key' => (string) Str::uuid()]);
    if ($case === 'owner') {
        $response->assertNotFound();
    } else {
        $response->assertSessionHasErrors();
    }
    expect($run->fresh()->getAttribute('web_requested_at'))->toBeNull()->and(AnalysisRun::count())->toBe(1);
    Http::assertNothingSent();
    Bus::assertNothingDispatched();
})->with(['owner', 'missing', 'disabled', 'signature', 'selection', 'invalid']);

test('orchestration waits for a durable web request and rejects a substituted authorization', function () {
    config(['file_search.provider_project_key' => $this->manifest['provider_project_key'], 'file_search.operational_policy' => $this->manifest['policy'], 'file_search.api_key' => 'fictitious-worker-key']);
    app(FileSearchTrialWorker::class)->within($this->auth, 'synthetic-operator', function () {
        expect(app(WebAnalysisExecution::class)->step($this->run->id, $this->hash))->toBe('wait');
        expect(fn () => app(WebAnalysisExecution::class)->step($this->run->id, str_repeat('0', 64)))->toThrow(RuntimeException::class);
    });
    expect($this->run->fresh()->fileSearch)->toBeNull();
    Http::assertNothingSent();
});

test('one web request traverses existing document A science and verified products without manual transitions', function () {
    $run = $this->run;
    app(RequestAuthorizedWebAnalysis::class)->handle($run->project->user, $run->project, AnalysisRunFixtures::ids($run->project));
    config(['file_search.provider_project_key' => $this->manifest['provider_project_key'], 'file_search.operational_policy' => $this->manifest['policy'], 'file_search.api_key' => 'fictitious-worker-key']);
    app(FileSearchTrialWorker::class)->within($this->auth, 'synthetic-operator', function () use ($run) {
        $router = app(WebAnalysisExecution::class);
        expect($router->step($run->id, $this->hash))->toBe('document');
        $provider = new FileSearchTrialFakeProvider($run->id);
        Http::fake(['https://generativelanguage.googleapis.com/*' => $provider(...)]);
        for ($i = 0; $i < 13; $i++) {
            integratedDue($run);
            (new AdvanceFileSearchPreparation($run->id))->handle(app(LocalPreparationWork::class));
        }
        expect($router->step($run->id, $this->hash))->toBe('science');
        ScientificFixtures::fake($run->fresh(), providerContract: true);
        for ($i = 0; $i < 15; $i++) {
            integratedAdvance($run);
        }
        expect($run->fresh()->status)->toBe(AnalysisRunStatus::Completed);
        expect($router->step($run->id, $this->hash))->toBe('done')->and($router->step($run->id, $this->hash))->toBe('done');
        expect(Storage::disk('local')->exists('private/file-search-trials/'.$run->id.'/cut-A.json'))->toBeTrue();
        expect(app(FileSearchTrialWorker::class)->daemonArguments($run->id)['--timeout'])->toBe(90);
        // The production boundary correctly forbids rebinding one process. Native units are separate.
        expect(fn () => app(FileSearchTrialWorker::class)->daemonArguments($run->id, science: true))->toThrow(RuntimeException::class, 'worker_boundary_already_bound');
        app(SystemdWorkerBoundary::class)->reset();
        expect(app(FileSearchTrialWorker::class)->daemonArguments($run->id, science: true)['connection'])->toBe('scientific_trial');
    });
    SupervisedTrialRuntime::closeDefaults();
    $this->actingAs($run->project->user);
    foreach (['docx', 'html', 'json'] as $format) {
        $this->get(route('projects.analyses.download', [$run->project, $run, $format]))->assertOk();
    }
    $this->actingAs(User::factory()->create())->get(route('projects.analyses.download', [$run->project, $run, 'docx']))->assertNotFound();
});

test('orchestration halts on documentary uncertainty without recovery replay or products', function () {
    $run = $this->run;
    app(RequestAuthorizedWebAnalysis::class)->handle($run->project->user, $run->project, AnalysisRunFixtures::ids($run->project));
    config(['file_search.provider_project_key' => $this->manifest['provider_project_key'], 'file_search.operational_policy' => $this->manifest['policy'], 'file_search.api_key' => 'fictitious-worker-key']);
    app(FileSearchTrialWorker::class)->within($this->auth, 'synthetic-operator', function () use ($run) {
        app(WebAnalysisExecution::class)->step($run->id, $this->hash);
        $p = $run->fresh()->fileSearch;
        $p->forceFill(['preparation_status' => 'preparing'])->save();
        $p->forceFill(['preparation_status' => 'needs_review', 'error_code' => 'document_session_or_result_lost'])->save();
        expect(fn () => app(WebAnalysisExecution::class)->step($run->id, $this->hash))->toThrow(RuntimeException::class);
        expect($p->fresh()->preparation_status->value)->toBe('needs_review');
    });
    Http::assertNothingSent();
});

test('two independent web requests serialize on the same durable approved run', function () {
    $code = <<<'PHP'
require $argv[1].'/vendor/autoload.php';
$app = require $argv[1].'/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
\Illuminate\Support\Facades\Http::preventStrayRequests();
\Illuminate\Support\Facades\Http::fake();
config(['filesystems.disks.documents.root' => $argv[3]]);
$public = file_get_contents($argv[2].'/authority.pub');
$app->instance(\App\Services\Operations\WebAnalysisApproval::class,
    \App\Services\Operations\WebAnalysisApproval::forTesting($argv[2], hash('sha256', $public)));
$run = \App\Models\AnalysisRun::query()->sole();
try {
    $result = $app->make(\App\Actions\RequestAuthorizedWebAnalysis::class)->handle(
        $run->project->user, $run->project, $run->runDocuments()->pluck('document_id')->all());
    echo $result->id;
} catch (\App\Exceptions\ProjectFilesBusy) {
    echo 'busy';
    exit(20);
}
PHP;
    $args = [PHP_BINARY, '-r', $code, base_path(), $this->dir, Storage::disk('documents')->path('')];
    $env = ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => 'stateoftheart_testing', 'DB_URL' => '',
        'GEMINI_API_KEY' => '', 'GEMINI_PROBE_ALLOW_REAL' => 'false', 'APP_KEY' => config('app.key')];
    $one = new Process($args, base_path(), $env);
    $two = new Process($args, base_path(), $env);
    try {
        $one->setTimeout(30)->start();
        $two->setTimeout(30)->start();
        $one->wait();
        $two->wait();
        expect([$one->getExitCode(), $two->getExitCode()])->toContain(0);
        foreach ([$one, $two] as $process) {
            expect(in_array($process->getExitCode(), [0, 20], true))->toBeTrue($process->getErrorOutput());
            if ($process->getExitCode() === 20) {
                expect($process->getOutput())->toBe('busy');
                // Existing physical exclusion is deliberately nonblocking; a later retry reuses the run.
                $retry = new Process($args, base_path(), $env);
                $retry->setTimeout(30)->mustRun();
                expect($retry->getOutput())->toBe((string) $this->run->id);
            } else {
                expect($process->getOutput())->toBe((string) $this->run->id);
            }
        }
        expect(AnalysisRun::count())->toBe(1)->and($this->run->fresh()->getAttribute('web_authorization_sha256'))->toBe($this->hash);
    } finally {
        if ($one->isRunning()) {
            $one->stop();
        }
        if ($two->isRunning()) {
            $two->stop();
        }
    }
    Http::assertNothingSent();
});

test('an independently valid RSA signature cannot authorize an expired web packet', function () {
    $packet = Packet::read($this->dir.'/packet.json');
    $issued = new DateTimeImmutable('-16000 seconds', new DateTimeZone('UTC'));
    $packet['created_at'] = $issued->modify('-1 second')->format('Y-m-d\TH:i:s.u\Z');
    $packet['manifest']['issued_at'] = $issued->format('Y-m-d\TH:i:s.u\Z');
    $packet['manifest']['expires_at'] = $issued->modify('+15000 seconds')->format('Y-m-d\TH:i:s.u\Z');
    [, $prefix, $public, $hash] = FileSearchSignedFixture::issue($packet['manifest']);
    $envelope = json_decode(file_get_contents($prefix.'.json'), true, 32, JSON_THROW_ON_ERROR);
    expect(Packet::verify($packet, $envelope, $public, hash('sha256', $public), allowExpired: true)['run'])->toBe($this->run->id);
    file_put_contents($this->dir.'/packet.json', Packet::json($packet));
    copy($prefix.'.json', $this->dir.'/approved.json');
    file_put_contents($this->dir.'/authority.pub', $public);
    file_put_contents($this->dir.'/approved.sha256', $hash);
    app()->instance(WebAnalysisApproval::class, WebAnalysisApproval::forTesting($this->dir, hash('sha256', $public)));
    expect(fn () => app(WebAnalysisApproval::class)->read())->toThrow(RuntimeException::class, 'packet_time');
    $this->actingAs($this->run->project->user)->post(route('projects.analyses.start', [$this->run->project, $this->run]))->assertSessionHasErrors('analysis');
    expect($this->run->fresh()->getAttribute('web_requested_at'))->toBeNull();
    Http::assertNothingSent();
});

test('active observation never opens the ledger even when its exclusive lock is held', function () {
    $run = $this->run;
    app(RequestAuthorizedWebAnalysis::class)->handle($run->project->user, $run->project, AnalysisRunFixtures::ids($run->project));
    config(['file_search.provider_project_key' => $this->manifest['provider_project_key'], 'file_search.operational_policy' => $this->manifest['policy']]);
    app(FileSearchTrialWorker::class)->within($this->auth, 'synthetic-operator', function () use ($run) {
        app(WebAnalysisExecution::class)->step($run->id, $this->hash);
    });
    $before = file_get_contents($this->ledger);
    $locked = fopen($this->ledger, 'r+b');
    expect(flock($locked, LOCK_EX | LOCK_NB))->toBeTrue();
    try {
        expect(app(WebAnalysisExecution::class)->observe($run->id, $this->hash, 'document'))->toBe('busy');
        expect(fn () => app(WebAnalysisExecution::class)->observe($run->id, $this->hash, 'wait'))->toThrow(RuntimeException::class, 'web_execution_review');
    } finally {
        flock($locked, LOCK_UN);
        fclose($locked);
    }
    expect(file_get_contents($this->ledger))->toBe($before);
    Http::assertNothingSent();
});
