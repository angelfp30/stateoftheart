<?php

namespace App\Services\Analysis;

use App\Models\AnalysisRun;
use App\Models\RunScientificProcessing;
use App\Models\RunStage;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/** Private reader. Never imports caller-supplied packages as authority. */
final class ScientificResults
{
    /** @return array<string,mixed> */
    public function get(User $owner, AnalysisRun $run, string $stage, ?int $document = null): array
    {
        $run = $run->fresh();
        Gate::forUser($owner)->authorize('view', $run);
        $processing = RunScientificProcessing::query()->findOrFail($run->id);
        if (! hash_equals($processing->fingerprint, ScientificProfile::fingerprint($processing->snapshot))) {
            throw new ScientificFailure('snapshot_integrity');
        }
        $provenance = ScientificProfile::provenance($processing->snapshot);
        $row = RunStage::query()->where('run_id', $run->id)->where('stage', $stage)->where('run_document_id', $document)->firstOrFail();
        if (! ($row->state === 'completed' || (in_array($stage, ['P5', 'P6'], true) && in_array($row->state, ['failed', 'uncertain'], true)))
            || ($row->result_body !== null && ! hash_equals((string) $row->result_sha256, hash('sha256', $row->result_body)))
            || ($row->state === 'completed' && $row->result_body === null)) {
            throw new ScientificFailure('result_unavailable');
        }
        foreach ($row->dependencies ?? [] as $dependency) {
            $source = RunStage::query()->where('run_id', $run->id)->whereKey($dependency['id'])->firstOrFail();
            self::assertDependency($source, $dependency, $stage === 'P6');
        }
        $result = $row->result_body === null ? [
            'id' => self::observationHash($row), 'stage' => $stage, ...$provenance, 'run_id' => $run->id,
            'model' => RunScientificProcessing::query()->findOrFail($run->id)->snapshot['model'],
            'technical_valid' => false, 'error' => $row->error_code, 'observation_only' => true,
            ...($stage === 'P5' ? ['usage_matches' => []] : ['claims' => [], 'coverage' => []]),
            'status' => $row->state, 'semantic_review' => 'required', 'scientifically_approved' => false,
        ] : json_decode($row->result_body, true, 512, JSON_THROW_ON_ERROR);
        if (($result['run_id'] ?? null) !== $run->id || ($result['simulation_only'] ?? null) !== $provenance['simulation_only']
            || (ScientificProfile::provider($processing->snapshot) && array_intersect_key($result, $provenance) != $provenance)) {
            throw new ScientificFailure('result_identity');
        }
        if ($stage === 'P1') {
            $result['retrieval'] = $this->get($owner, $run, 'F2.4', $document);
        } elseif ($stage === 'P2') {
            $result['p1_results'] = [];
            foreach ($run->runDocuments()->orderBy('id')->get() as $selected) {
                $result['p1_results'][] = $this->get($owner, $run, 'P1', $selected->id);
            }
        } elseif ($stage === 'P3') {
            $result['p2_result'] = $this->get($owner, $run, 'P2');
        } elseif ($stage === 'P4') {
            $result['p3_result'] = $this->get($owner, $run, 'P3');
        }
        if ($stage === 'P5') {
            $result['p4_result'] = $this->get($owner, $run, 'P4');
            if ($row->result_body === null) {
                // Explicit durable failure diagnostic; never fabricate a successful P5 result or resend it.
                $result['p1_p2_p3_p4_inputs_sha256'] = hash('sha256', json_encode($result['p4_result'], JSON_THROW_ON_ERROR));
                $result['blocks_sha256'] = $result['p4_result']['blocks_sha256'];
            }
        } elseif ($stage === 'P6') {
            $result['p5_result'] = $this->get($owner, $run, 'P5');
            if ($row->result_body === null) {
                $result['p1_p2_p3_p4_p5_inputs_sha256'] = hash('sha256', json_encode($result['p5_result'], JSON_THROW_ON_ERROR));
                $result['blocks_sha256'] = $result['p5_result']['blocks_sha256'];
            }
        }
        $response = $row->response_body === null ? null : base64_decode($row->response_body, true);
        if (($row->request_body !== null && ! hash_equals((string) $row->request_sha256, hash('sha256', $row->request_body)))
            || ($row->response_body !== null && ($response === false || ! hash_equals((string) $row->response_sha256, hash('sha256', $response))))) {
            throw new ScientificFailure('transport_record_integrity');
        }
        $result['request'] = $row->request_body === null ? null : json_decode($row->request_body, true, 512, JSON_THROW_ON_ERROR);
        $result['response_body'] = $response;
        if (ScientificProfile::provider($processing->snapshot) && $row->result_body === null) {
            $receipt = app(ScientificReceipt::class)->read($processing, $row);
            $result['provider'] = $receipt['provider'] ?? null;
        }

        return $result;
    }

    public static function observationHash(RunStage $row): string
    {
        return hash('sha256', json_encode([$row->id, $row->state, $row->request_sha256, $row->response_sha256,
            $row->result_sha256, $row->error_code], JSON_THROW_ON_ERROR));
    }

    /** @param array<string,mixed> $dependency */
    public static function assertDependency(RunStage $source, array $dependency, bool $allowP5Diagnostic = false): void
    {
        $diagnostic = $allowP5Diagnostic && $source->stage === 'P5' && in_array($source->state, ['failed', 'uncertain'], true)
            && isset($dependency['observation_sha256'])
            && hash_equals($dependency['observation_sha256'], self::observationHash($source));
        if ((! $diagnostic && $source->state !== 'completed') || $source->result_sha256 !== $dependency['sha256']
            || ($source->result_body !== null && ! hash_equals((string) $source->result_sha256, hash('sha256', $source->result_body)))) {
            throw new ScientificFailure('dependency_integrity');
        }
    }
}
