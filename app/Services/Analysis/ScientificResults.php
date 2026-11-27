<?php

namespace App\Services\Analysis;

use App\Models\AnalysisRun;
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
        $row = RunStage::query()->where('run_id', $run->id)->where('stage', $stage)->where('run_document_id', $document)->firstOrFail();
        if ($row->state !== 'completed' || $row->result_body === null || ! hash_equals((string) $row->result_sha256, hash('sha256', $row->result_body))) {
            throw new ScientificFailure('result_unavailable');
        }
        foreach ($row->dependencies ?? [] as $dependency) {
            $source = RunStage::query()->where('run_id', $run->id)->whereKey($dependency['id'])->firstOrFail();
            if ($source->state !== 'completed' || $source->result_sha256 !== $dependency['sha256']
                || ! hash_equals((string) $source->result_sha256, hash('sha256', (string) $source->result_body))) {
                throw new ScientificFailure('dependency_integrity');
            }
        }
        $result = json_decode($row->result_body, true, 512, JSON_THROW_ON_ERROR);
        if (($result['run_id'] ?? null) !== $run->id || ($result['simulation_only'] ?? null) !== true) {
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
        $response = $row->response_body === null ? null : base64_decode($row->response_body, true);
        if (($row->request_body !== null && ! hash_equals((string) $row->request_sha256, hash('sha256', $row->request_body)))
            || ($row->response_body !== null && ($response === false || ! hash_equals((string) $row->response_sha256, hash('sha256', $response))))) {
            throw new ScientificFailure('transport_record_integrity');
        }
        $result['request'] = $row->request_body === null ? null : json_decode($row->request_body, true, 512, JSON_THROW_ON_ERROR);
        $result['response_body'] = $response;

        return $result;
    }
}
