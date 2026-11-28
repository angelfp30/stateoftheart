<?php

namespace Tests\Support;

use App\Actions\CreateAnalysisRun;
use App\Actions\RequestFileSearchPreparation;
use App\Jobs\AdvanceFileSearchPreparation;
use App\Models\Document;
use App\Models\Project;
use App\Services\Analysis\AnalysisConfiguration;
use App\Services\FileSearch\FileSearchDocumentClock;
use App\Services\FileSearch\LocalPreparationWork;
use App\Services\FileSearch\OperationalPolicy;
use App\Services\Gemini\ProbeFixtures;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

final class EvidenceRetrievalFixtures
{
    public static function corpus(): array
    {
        $directory = getenv('EVIDENCE_CORPUS_PATH');
        if ($directory === false || $directory === '') {
            $samples = array_intersect_key((new ProbeFixtures)->all(), array_flip(['text', 'table', 'encoding', 'last-page', 'isolation']));

            return array_map(fn ($sample) => ['bytes' => $sample['bytes'], 'fragment' => $sample['answer'],
                'page' => $sample['page'], 'anchors' => []], $samples);
        }
        $reference = file_get_contents($directory.'/referencia_corpus.json');
        if ($reference === false || hash('sha256', $reference) !== '1c8be3df752b9d0e56a5c674b7b22b8d5e5f50023391c0513774078c8d1aa0c9') {
            throw new RuntimeException('Approved corpus reference differs.');
        }
        $data = json_decode($reference, true, 64, JSON_THROW_ON_ERROR);
        if ($data['corpus_id'] !== 'feedback-intro-v1-20261125' || count($data['documents']) !== 5) {
            throw new RuntimeException('Unexpected approved corpus.');
        }
        $samples = [];
        foreach ($data['documents'] as $document) {
            $bytes = file_get_contents($directory.'/'.$document['filename']);
            if ($bytes === false || strlen($bytes) !== $document['bytes'] || hash('sha256', $bytes) !== $document['sha256']) {
                throw new RuntimeException('Approved PDF differs.');
            }
            $anchor = array_values(array_filter($document['anchors'], fn ($anchor) => $anchor['page'] === 2))[0];
            $samples[$document['id']] = ['bytes' => $bytes, 'fragment' => $anchor['text'], 'page' => $anchor['page'], 'anchors' => $document['anchors']];
        }
        if (array_sum(array_map(fn ($sample) => strlen($sample['bytes']), $samples)) !== 49934) {
            throw new RuntimeException('Approved corpus size differs.');
        }

        return $samples;
    }

    /** Actual F2.3 C3/C4/C6 preparation with HTTP fake, never a forged ready row. */
    public static function ready(?array $samples = null, ?\Closure $onRequested = null, ?\Closure $beforeRun = null): array
    {
        Storage::fake('documents', ['throw' => true]);
        Bus::fake();
        config(['file_search.simulate_store_creation' => true, 'file_search.simulate_document_preparation' => true,
            'file_search.simulate_inventory_verification' => true, 'file_search.allow_real' => true,
            'file_search.api_key' => 'synthetic-retrieval-key', 'file_search.provider_project_key' => 'projects/123456789012',
            'file_search.operational_policy' => OperationalPolicy::inventorySimulation()]);
        $project = Project::factory()->create(['research_topic' => 'Resultados declarados de retroalimentación en programación']);
        $samples ??= self::corpus();
        foreach ($samples as $name => $sample) {
            $path = 'projects/'.$project->id.'/'.Str::uuid().'.pdf';
            Document::factory()->for($project)->create(['private_path' => $path, 'original_name' => $name.'.pdf',
                'sha256' => hash('sha256', $sample['bytes']), 'size' => strlen($sample['bytes'])]);
            Storage::disk('documents')->put($path, $sample['bytes']);
        }
        if ($beforeRun !== null) {
            $beforeRun($project);
        }
        $run = app(CreateAnalysisRun::class)->handle($project->user, $project, AnalysisRunFixtures::ids($project), (string) Str::uuid(), AnalysisConfiguration::documentSimulation());
        $preparation = app(RequestFileSearchPreparation::class)->handle($project->user, $run);
        if ($onRequested !== null) {
            config(['file_search.allow_real' => false, 'gemini.allow_real' => false]);
            $onRequested($run, $preparation);
            config(['file_search.allow_real' => true]);
        }
        $clock = new InventorySimulationClock(CarbonImmutable::parse(DB::selectOne('select clock_timestamp() as instant')->instant));
        app()->instance(FileSearchDocumentClock::class, $clock);
        $provider = new FileSearchTrialFakeProvider($run->id);
        Http::fake(['https://generativelanguage.googleapis.com/*' => $provider(...)]);
        for ($step = 0; $step < 100; $step++) {
            $current = $preparation->fresh();
            if ($current->preparation_status->value === 'ready') {
                config(['file_search.allow_real' => false, 'gemini.allow_real' => false]);
                Http::swap(new Factory);
                Http::preventStrayRequests();

                return [$run->fresh(), $current, $samples];
            }
            $next = $current->getAttribute('next_action_at');
            if ($next === null) {
                throw new RuntimeException('Synthetic preparation stopped: '.json_encode(['step' => $step, 'status' => $current->preparation_status->value, 'error' => $current->getAttribute('error_code'), 'pause' => $current->providerControl?->getAttribute('pause_code'), 'operations' => $current->operations()->get()->map->only(['kind', 'state', 'error_code'])->all()]));
            }
            $clock->elapsed += max(0, $clock->now()->diffInSeconds($next, false));
            (new AdvanceFileSearchPreparation($run->id))->handle(app(LocalPreparationWork::class));
        }
        throw new RuntimeException('Synthetic preparation did not reach ready.');
    }

    public static function response(array $annotations, string $text = 'Retrieved evidence.'): array
    {
        return ['id' => 'synthetic-evidence-response', 'model' => 'gemini-4-hydrogen', 'status' => 'completed',
            'steps' => [['type' => 'model_output', 'content' => [['type' => 'text', 'text' => $text, 'annotations' => $annotations]]]]];
    }
}
