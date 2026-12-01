<?php

use App\Actions\CreateAnalysisRun;
use App\Actions\RequestFileSearchPreparation;
use App\Actions\RequestScientificProcessing;
use App\Jobs\AdvanceFileSearchPreparation;
use App\Jobs\AdvanceScientificProcessing;
use App\Models\Document;
use App\Models\Project;
use App\Models\RunScientificProcessing;
use App\Services\Analysis\ScientificProcessing;
use App\Services\Analysis\ScientificProfile;
use App\Services\FileSearch\FileSearchDocumentClock;
use App\Services\FileSearch\FileSearchTrial;
use App\Services\FileSearch\LocalPreparationWork;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\AnalysisRunFixtures;
use Tests\Support\FileSearchSignedFixture;
use Tests\Support\FileSearchTrialFakeProvider;
use Tests\Support\InventorySimulationClock;
use Tests\Support\P1Fixtures;
use Tests\Support\ScientificFixtures;

function integratedConfigure(): void
{
    // fake() retains only throw by default: preserve shared runtime visibility too.
    Storage::fake('documents', [...config('filesystems.disks.documents'), 'throw' => true]);
    Storage::fake('local', [...config('filesystems.disks.local'), 'throw' => true]);
    Storage::fake('scientific_products', [...config('filesystems.disks.scientific_products'), 'throw' => true]);
    Bus::fake();
    Http::swap(new Factory);
    Http::preventStrayRequests();
    config(['file_search.simulate_trial' => true, 'file_search.simulate_store_creation' => true,
        'file_search.simulate_document_preparation' => true, 'file_search.simulate_inventory_verification' => true,
        'file_search.simulate_cleanup' => true, 'file_search.allow_real' => true,
        'file_search.api_key' => 'synthetic-integrated-key', 'file_search.provider_project_key' => 'projects/123456789012', 'gemini.allow_real' => false]);
    app()->instance(FileSearchDocumentClock::class, new InventorySimulationClock(CarbonImmutable::parse(DB::selectOne('select clock_timestamp() as instant')->instant)));
    app(FileSearchDocumentClock::class)->now();
}

function integratedInput(?Closure $change = null, int $documentCount = 5): array
{
    $project = Project::factory()->create(['research_topic' => 'Resultados declarados de retroalimentación en programación']);
    // Existing technical fixtures only; do not read private evaluation expectations.
    $previous = getenv('EVIDENCE_CORPUS_PATH');
    putenv('EVIDENCE_CORPUS_PATH');
    try {
        $samples = P1Fixtures::samples();
    } finally {
        putenv($previous === false ? 'EVIDENCE_CORPUS_PATH' : 'EVIDENCE_CORPUS_PATH='.$previous);
    }
    for ($i = count($samples) + 1; $i <= $documentCount; $i++) {
        $samples['synthetic-extra-'.$i] = ['bytes' => reset($samples)['bytes']."\n% synthetic-extra-".$i."\n"];
    }
    foreach ($samples as $name => $sample) {
        $path = 'projects/'.$project->id.'/'.Str::uuid().'.pdf';
        Document::factory()->for($project)->create(['private_path' => $path, 'original_name' => $name.'.pdf',
            'sha256' => hash('sha256', $sample['bytes']), 'size' => strlen($sample['bytes'])]);
        Storage::disk('documents')->put($path, $sample['bytes']);
    }
    $policy = array_replace(FileSearchTrial::policy(), ['request_window_seconds' => 15000]);
    config(['file_search.operational_policy' => $policy]);
    $run = app(CreateAnalysisRun::class)->handle($project->user, $project, AnalysisRunFixtures::ids($project), (string) Str::uuid(), FileSearchTrial::configuration());
    $issued = app(FileSearchDocumentClock::class)->now()->utc()->subSecond();
    $manifest = ['simulation_only' => false, 'run_id' => $run->id, 'project_id' => $project->id,
        'owner_id' => $project->user_id, 'operator' => 'synthetic-operator',
        'provider_project_key' => 'projects/123456789012', 'input_fingerprint' => $run->input_fingerprint,
        'profile' => $run->configuration_snapshot['indexing_profile'], 'policy' => $policy,
        'documents' => $run->runDocuments()->orderBy('position')->get()->map(fn ($d) => $d->only(['id', 'document_id', 'position', 'size_snapshot', 'sha256_snapshot']))->all(),
        'issued_at' => $issued->format('Y-m-d\TH:i:s.u\Z'), 'expires_at' => $issued->addSeconds(15000)->format('Y-m-d\TH:i:s.u\Z'),
        'version' => 2, 'scientific_profile' => ScientificProfile::providerSnapshot($documentCount),
        'budgets' => ['preparation' => 86, 'science' => 2 * $documentCount + 5, 'cleanup' => 40, 'total' => 131 + 2 * $documentCount],
        'windows' => ['preparation' => 7200, 'science' => 3600, 'cleanup' => 4200],
        'operations' => ['prepare', 'F2.4', 'P1', 'P2', 'P3', 'P4', 'P5', 'P6', 'cleanup'],
        'local_input' => ['bytes_per_request' => 375000, 'estimated_tokens_per_request' => 125000]];
    if ($change !== null) {
        $change($manifest);
    }
    [$authorization, $prefix, $public, $hash] = FileSearchSignedFixture::issue($manifest);

    return [$run, $authorization, $prefix, $manifest, $public, $hash];
}

function integratedDue($run): void
{
    $clock = app(FileSearchDocumentClock::class);
    $p = $run->fresh()->fileSearch;
    foreach ([$p->next_action_at, $p->providerControl->next_request_at] as $due) {
        if ($due !== null) {
            $clock->elapsed += max(0, $clock->now()->diffInSeconds($due, false));
        }
    }
    $clock->elapsed += 0.01;
    $clock->now();
}

function integratedPrepare($run): void
{
    $p = app(RequestFileSearchPreparation::class)->handle($run->project->user, $run);
    $profile = app(FileSearchTrial::class)->scientificProfile();
    app(RequestScientificProcessing::class)->handle($run->project->user, $run, $profile['model'], $profile);
    $provider = new FileSearchTrialFakeProvider($run->id);
    Http::fake(['https://generativelanguage.googleapis.com/*' => $provider(...)]);
    for ($i = 0; $i < 13; $i++) {
        integratedDue($run);
        (new AdvanceFileSearchPreparation($run->id))->handle(app(LocalPreparationWork::class));
    }
    expect($p->fresh()->preparation_status->value)->toBe('ready');
    expect(app(FileSearchTrial::class)->inspect($run->id))->toBe('science');
    ScientificFixtures::fake($run->fresh(), providerContract: true);
}

function integratedAdvance($run): void
{
    integratedDue($run);
    $p = RunScientificProcessing::query()->findOrFail($run->id);
    (new AdvanceScientificProcessing($run->id, $p->generation))->handle(app(ScientificProcessing::class));
}
