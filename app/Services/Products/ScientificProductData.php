<?php

namespace App\Services\Products;

use App\Enums\AnalysisRunStatus;
use App\Models\AnalysisRun;
use App\Models\RunScientificProcessing;
use App\Models\RunStage;
use App\Models\User;
use App\Services\Analysis\ScientificFailure;
use App\Services\Analysis\ScientificProfile;
use App\Services\Analysis\ScientificReceipt;
use App\Services\Analysis\ScientificResults;
use App\Support\BibliographicMetadata;
use Illuminate\Support\Facades\Gate;

/** Builds offline products exclusively from the authorized, persisted reader. */
final class ScientificProductData
{
    public const NOTICE = 'Resultado técnico de simulación. Las relaciones, correspondencias y afirmaciones son propuestas semánticas; revisión científica pendiente. Las citas no certifican verdad científica.';

    public const REFERENCES = 'Referencias documentales internas [D n], conservando los marcadores [D1], [D2], etc. de P4. Se identifica cada fuente utilizada por nombre archivado y SHA-256; autores, año, título bibliográfico y DOI no verificados: no se completan ni se inventan. Estilo bibliográfico definitivo pendiente.';

    /** @return array<string,mixed> */
    public function build(User $owner, AnalysisRun $run): array
    {
        $run = $run->fresh();
        Gate::forUser($owner)->authorize('view', $run);
        $reader = app(ScientificResults::class);
        $processing = RunScientificProcessing::query()->find($run->id);
        $snapshot = $processing?->snapshot;
        $provenance = $snapshot === null ? ['simulation_only' => true] : ScientificProfile::provenance($snapshot);
        $units = [];
        $packages = [];
        foreach (RunStage::query()->where('run_id', $run->id)->orderBy('position')->get() as $row) {
            $units[] = ['id' => $row->id, 'stage' => $row->stage, 'document' => $row->run_document_id,
                'state' => $row->state, 'result_sha256' => $row->result_sha256, 'error' => $row->error_code];
            if ($processing !== null && ScientificProfile::provider($processing->snapshot)) {
                $receipt = app(ScientificReceipt::class)->read($processing, $row);
                $units[array_key_last($units)]['provider'] = $receipt['provider'] ?? null;
            }
            if ($row->state === 'completed' || (in_array($row->stage, ['P5', 'P6'], true) && in_array($row->state, ['failed', 'uncertain'], true))) {
                $package = $reader->get($owner, $run, $row->stage, $row->run_document_id);
                $packages[$row->stage][$row->run_document_id ?? 0] = $package;
                if (array_key_exists('provider', $package)) {
                    $units[array_key_last($units)]['provider'] = $package['provider'];
                }
            }
        }
        $p2 = $packages['P2'][0] ?? null;
        $p3 = $packages['P3'][0] ?? null;
        $p4 = $packages['P4'][0] ?? null;
        $p5 = $packages['P5'][0] ?? null;
        $p6 = $packages['P6'][0] ?? null;
        $documents = [];
        $bibliographies = [];
        foreach ($run->runDocuments()->orderBy('id')->get() as $index => $selected) {
            $p1 = $packages['P1'][$selected->id] ?? null;
            $metadata = BibliographicMetadata::validate($selected->bibliographic_metadata_snapshot);
            if ($metadata !== null) {
                $bibliographies[$selected->id] = $metadata;
            }
            if ($p1 !== null && ($p1['run_document_id'] !== $selected->id || $p1['document_id'] !== $selected->document_id
                || $p1['original_sha256'] !== $selected->sha256_snapshot || $p1['input_fingerprint'] !== $run->input_fingerprint)) {
                throw new ScientificFailure('product_document_identity');
            }
            $documents[] = ['label' => 'D'.($index + 1), 'document_ref' => 'document:'.$selected->document_id,
                'run_document_id' => $selected->id, 'document_id' => $selected->document_id,
                'original_name' => $selected->original_name_snapshot, 'sha256' => $selected->sha256_snapshot,
                'bibliography_verified' => false,
                'extraction' => $p1 === null ? null : $this->section($p1, ['id', 'facts', 'fields', 'supported_count', 'status', 'error', 'evidence'])];
        }
        $blocks = $p4['writing_blocks'] ?? [];
        $docx = ($p4['technical_valid'] ?? false) === true && $blocks !== [];
        if ($docx) {
            if (! hash_equals($p4['blocks_sha256'], hash('sha256', json_encode($blocks, JSON_THROW_ON_ERROR)))) {
                throw new ScientificFailure('product_blocks_integrity');
            }
            foreach ($blocks as $index => $block) {
                if ($block['run_id'] !== $run->id || $block['position'] !== $index + 1
                    || ! hash_equals($block['content_sha256'], hash('sha256', $block['content']))) {
                    throw new ScientificFailure('product_block_identity');
                }
            }
            foreach ([$p5, $p6] as $annotation) {
                if ($annotation !== null && ($annotation['blocks_sha256'] ?? null) !== $p4['blocks_sha256']) {
                    throw new ScientificFailure('product_annotation_identity');
                }
            }
        }
        $complete = $run->status === AnalysisRunStatus::Completed && $docx
            && ($p5['technical_valid'] ?? false) === true && ($p6['technical_valid'] ?? false) === true
            && count($packages['P1'] ?? []) === count($documents)
            && count(array_filter($units, fn ($unit) => $unit['state'] !== 'completed')) === 0;
        $used = array_unique(array_merge([], ...array_column($blocks, 'related_document_refs')));

        $references = array_values(array_filter($documents, fn ($document) => in_array($document['document_ref'], $used, true)));
        foreach ($references as &$reference) {
            if (isset($bibliographies[$reference['run_document_id']])) {
                $reference['bibliographic_metadata'] = $bibliographies[$reference['run_document_id']];
                $reference['bibliographic_source'] = 'user';
                $reference['catalogue_text'] = BibliographicMetadata::reference($reference);
            }
        }
        unset($reference);

        return ['format_version' => $bibliographies === [] ? 1 : 2, 'run_id' => $run->id, 'project_id' => $run->project_id,
            'input_fingerprint' => $run->input_fingerprint, 'topic' => $run->topic_snapshot,
            'run_status' => $run->status->value, 'run_error' => $run->error_code,
            'availability' => $complete ? 'technically_complete' : 'partial',
            'docx_available' => $docx, ...$provenance, 'scientifically_approved' => false,
            'semantic_review' => 'required', 'notice' => isset($provenance['provenance'])
                ? ($provenance['simulation_only'] ? 'Prueba del cliente Gemini con HTTP fake y respuestas sintéticas. ' : 'Procesamiento mediante Gemini real. ')
                    .'Revisión científica pendiente. Las citas no certifican verdad científica.'
                : self::NOTICE, 'reference_policy' => $bibliographies === [] ? self::REFERENCES : BibliographicMetadata::NOTICE,
            'units' => $units, 'extraction' => $documents,
            'findings' => $p2 === null ? null : $this->section($p2, ['id', 'status', 'error', 'findings', 'candidate_count']),
            'gaps' => $p2 === null ? null : array_values(array_filter($p2['findings'], fn ($finding) => $finding['proposal']['type'] === 'research_gap')),
            'selection' => $p3 === null ? null : $this->section($p3, ['id', 'status', 'error', 'frozen', 'ready_for_p4', 'selection_snapshot', 'selection_sha256', 'planned_axes', 'protected_finding_refs', 'document_coverage']),
            'writing' => $p4 === null ? null : $this->section($p4, ['id', 'technical_valid', 'status', 'error', 'writing_blocks', 'blocks_sha256', 'warnings', 'writing_scope', 'semantic_checks_pending']),
            'utilization' => $p5 === null ? null : $this->section($p5, ['id', 'technical_valid', 'status', 'error', 'observation_only', 'proposal', 'usage_matches', 'source_usage', 'warnings', 'semantic_checks_pending']),
            'traceability' => $p6 === null ? null : $this->section($p6, ['id', 'technical_valid', 'status', 'error', 'observation_only', 'proposal', 'claims', 'coverage', 'warnings', 'semantic_checks_pending']),
            'references' => $references];
    }

    /** @param array<string,mixed> $package
     * @param  list<string>  $keys
     * @return array<string,mixed>
     */
    private function section(array $package, array $keys): array
    {
        return array_intersect_key($package, array_flip($keys));
    }
}
