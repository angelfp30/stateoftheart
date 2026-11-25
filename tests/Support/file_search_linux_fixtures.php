<?php

use App\Actions\CreateAnalysisRun;
use App\Actions\RequestFileSearchPreparation;
use App\Models\RunFileSearch;
use App\Services\FileSearch\FileSearchAdmission;
use App\Services\FileSearch\FileSearchDocumentClock;
use App\Services\FileSearch\FileSearchTrial;
use App\Services\FileSearch\FileSearchTrialAuthorization;
use App\Services\FileSearch\FileSearchTrialWorker;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\AnalysisRunFixtures;
use Tests\Support\FileSearchQueueSimulationClock;
use Tests\Support\FileSearchSignedFixture;
use Tests\Support\FileSearchTrialFakeProvider;
use Tests\Support\InventorySimulationClock;

function linuxConfigureFixture(): void
{
    Storage::fake('documents', ['throw' => true]);
    Storage::fake('local', ['throw' => true]);
    Http::preventStrayRequests();
    config(['file_search.simulate_trial' => true, 'file_search.simulate_store_creation' => true,
        'file_search.simulate_document_preparation' => true, 'file_search.simulate_inventory_verification' => true,
        'file_search.simulate_cleanup' => true, 'file_search.allow_real' => true,
        'file_search.api_key' => 'synthetic-linux-key', 'file_search.provider_project_key' => 'projects/123456789012',
        'file_search.operational_policy' => FileSearchTrial::policy()]);
}

/** @return array{RunFileSearch, FileSearchTrialAuthorization, string, string} */
function linuxTrial(): array
{
    $project = AnalysisRunFixtures::project();
    $run = app(CreateAnalysisRun::class)->handle($project->user, $project, AnalysisRunFixtures::ids($project),
        (string) Str::uuid(), FileSearchTrial::configuration());
    $issued = app(FileSearchDocumentClock::class)->now()->utc()->subSecond();
    $manifest = ['simulation_only' => false, 'run_id' => $run->id, 'project_id' => $project->id,
        'owner_id' => $project->user_id, 'operator' => 'synthetic-operator',
        'provider_project_key' => 'projects/123456789012', 'input_fingerprint' => $run->input_fingerprint,
        'profile' => $run->configuration_snapshot['indexing_profile'], 'policy' => FileSearchTrial::policy(),
        'documents' => $run->runDocuments()->orderBy('position')->get()->map(fn ($d) => $d->only(['id', 'document_id', 'position', 'size_snapshot', 'sha256_snapshot']))->all(),
        'issued_at' => $issued->format('Y-m-d\TH:i:s.u\Z'), 'expires_at' => $issued->addSeconds(10800)->format('Y-m-d\TH:i:s.u\Z')];
    [$authorization, $prefix, $public, $hash] = FileSearchSignedFixture::issue($manifest);
    $preparation = app(FileSearchTrialWorker::class)->within($authorization, 'synthetic-operator', function () use ($run) {
        $arguments = app(FileSearchTrialWorker::class)->daemonArguments($run->id);
        expect($arguments)->toBe(['connection' => 'file_search_trial', '--queue' => 'file-search-trial-'.$run->id,
            '--timeout' => 90, '--tries' => 1, '--sleep' => 1, '--max-time' => 10800])
            ->and(config('queue.connections.file_search_trial.retry_after'))->toBe(120);

        return app(RequestFileSearchPreparation::class)->handle($run->project->user, $run);
    });
    $descriptor = $prefix.'.worker.json';
    file_put_contents($descriptor, json_encode(['run_id' => $run->id, 'prefix' => $prefix, 'public' => $public, 'hash' => $hash,
        'documents_root' => Storage::disk('documents')->path(''), 'local_root' => Storage::disk('local')->path('')], JSON_THROW_ON_ERROR));

    return [$preparation, $authorization, $prefix, $descriptor];
}

/** Move only the fixture clock to an actual scheduled date; never used for 90/105/120 evidence. */
function linuxDue(RunFileSearch $p, InventorySimulationClock $clock): void
{
    $dates = [$p->fresh()->getAttribute('next_action_at'), $p->fresh()->providerControl->getAttribute('next_request_at')];
    foreach (DB::table('jobs')->where('queue', 'file-search-trial-'.$p->run_id)->get() as $row) {
        $dates[] = CarbonImmutable::createFromTimestampUTC($row->available_at);
    }
    foreach ($dates as $date) {
        if ($date !== null) {
            $clock->elapsed += max(0, $clock->now()->diffInSeconds($date, false));
        }
    }
    $clock->now();
}

/** Reach C4 or a DELETE using the existing workflow, without forging canonical rows. */
function linuxTarget(RunFileSearch $p, FileSearchTrialAuthorization $authorization, string $descriptor, string $kind): void
{
    $clock = new FileSearchQueueSimulationClock(app(FileSearchDocumentClock::class)->now());
    app()->instance(FileSearchDocumentClock::class, $clock);
    $provider = new FileSearchTrialFakeProvider($p->run_id);
    Http::fake(['https://generativelanguage.googleapis.com/*' => $provider(...)]);
    app(FileSearchTrialWorker::class)->within($authorization, 'synthetic-operator', function () use ($p, $kind, $clock) {
        $connection = app('queue')->connection('file_search_trial');
        for ($step = 0; $step < 20; $step++) {
            if ((str_starts_with($kind, 'delete_') && $p->fresh()->preparation_status->value === 'ready')
                || (! str_starts_with($kind, 'delete_') && $p->fresh()->remote_store_name !== null)) {
                break;
            }
            linuxDue($p, $clock);
            $job = $connection->pop('file-search-trial-'.$p->run_id);
            expect($job)->not->toBeNull();
            $job->fire();
        }
        if (str_starts_with($kind, 'delete_')) {
            expect($p->fresh()->preparation_status->value)->toBe('ready');
            $phase = $kind === 'delete_store' ? 'store_delete' : 'document_delete';
            for ($step = 0; $step < 25; $step++) {
                if (($p->fresh()->verification_checkpoint['cleanup']['phase'] ?? null) === $phase) {
                    break;
                }
                linuxDue($p, $clock);
                app(FileSearchAdmission::class)->cleanup($p->run->project->user, $p->run_id,
                    $p->fresh()->cleanup_status->value !== 'not_requested', true);
            }
            expect($p->fresh()->verification_checkpoint['cleanup']['phase'])->toBe($phase);
        }
    });
    linuxDue($p, $clock);
    $fixture = json_decode(file_get_contents($descriptor), true, 32, JSON_THROW_ON_ERROR);
    $fixture['clock'] = $clock->now()->format('Y-m-d\TH:i:s.u\Z');
    $fixture['target_kind'] = $kind;
    $fixture['action'] = str_starts_with($kind, 'delete_') ? 'cleanup' : 'work';
    file_put_contents($descriptor, json_encode($fixture, JSON_THROW_ON_ERROR));
}
