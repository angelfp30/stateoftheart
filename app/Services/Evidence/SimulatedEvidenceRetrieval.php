<?php

namespace App\Services\Evidence;

use App\Enums\AnalysisRunStatus;
use App\Enums\DocumentStatus;
use App\Enums\FileSearchCleanupStatus;
use App\Enums\FileSearchDocumentStatus;
use App\Enums\FileSearchPreparationStatus;
use App\Models\AnalysisRun;
use App\Models\RunFileSearch;
use App\Models\User;
use App\Services\Analysis\ScientificContext;
use App\Services\Analysis\ScientificFailure;
use App\Services\Analysis\ScientificProfile;
use App\Services\Documents\DocumentFiles;
use App\Services\FileSearch\ResourceNames;
use App\Services\FileSearch\VerificationCheckpoint;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use LogicException;

/** Explicit simulation seam. No production transport, run transition or P1 execution. */
final class SimulatedEvidenceRetrieval
{
    private const ENDPOINT = 'https://generativelanguage.googleapis.com/v1/interactions';

    /** @return array<string, mixed> Private reusable observation, never automatically serialized to UI. */
    public function handle(User $owner, AnalysisRun $run, string $question, string $model): array
    {
        $this->guard();
        if (trim($question) === '' || mb_strlen($question) > 4000 || ! mb_check_encoding($question, 'UTF-8')
            || preg_match('/\A[a-z][a-z0-9.-]{1,126}\z/', $model) !== 1) {
            throw new LogicException('Invalid simulated retrieval input.');
        }
        [$current, $preparation, $documents] = $this->inputs($owner, $run->id);
        $binding = $this->binding($current, $preparation, $documents);
        $request = ['model' => $model, 'store' => false, 'background' => false, 'input' => $question,
            'system_instruction' => ScientificContext::prompt('F2.4', ['instruction' => ScientificProfile::RETRIEVAL_INSTRUCTION])['instruction'],
            'tools' => [['type' => 'file_search', 'file_search_store_names' => [$preparation->remote_store_name], 'top_k' => 5]],
            'generation_config' => ['max_output_tokens' => 2048, 'thinking_level' => 'low']];
        // Intentionally no configured credential and no authorization of GeminiClient/FileSearchGateway.
        $response = ScientificContext::post('F2.4', $request);
        if (! $response->successful() || strlen($response->body()) > 2 * 1024 * 1024
            || ! is_object(json_decode($response->body())) || ! is_array($response->json())) {
            if (ScientificContext::current() !== null) {
                throw new ScientificFailure(! $response->successful() ? 'http_failure' : 'invalid_retrieval_response');
            }
            throw new LogicException('Invalid simulated retrieval response.');
        }
        $this->guard();
        [$afterRun, $afterPreparation, $afterDocuments] = $this->inputs($owner, $run->id);
        if ($binding !== $this->binding($afterRun, $afterPreparation, $afterDocuments)) {
            throw new LogicException('Retrieval inputs changed during simulation.');
        }
        $result = (new RetrievedEvidence)->evaluate($response->json(), $documents, $preparation->remote_store_name, $model);

        $observationId = hash('sha256', $binding.json_encode($request, JSON_THROW_ON_ERROR).$response->body());
        foreach ($result['items'] as $index => &$item) {
            $item['id'] = hash('sha256', $observationId.':'.$index);
        }
        unset($item);

        return ['id' => $observationId, 'simulation_only' => true, 'run_id' => $current->id, 'input_fingerprint' => $current->input_fingerprint,
            'binding_sha256' => $binding, 'model' => $model, 'request' => $request,
            'request_sha256' => hash('sha256', json_encode($request, JSON_THROW_ON_ERROR)),
            'response_sha256' => hash('sha256', $response->body()),
            'response_body' => $response->body(), 'retrieved_at' => now()->toIso8601String(), ...$result];
    }

    /** Revalidate an internally obtained observation after a downstream simulated call.
     * This checks current inputs; it does not authenticate caller-supplied evidence.
     *
     * @param  array<string, mixed>  $observation
     */
    public function assertCurrent(User $owner, AnalysisRun $run, array $observation): void
    {
        $this->guard();
        [$current, $preparation, $documents] = $this->inputs($owner, $run->id);
        if (($observation['run_id'] ?? null) !== $current->id
            || ($observation['binding_sha256'] ?? null) !== $this->binding($current, $preparation, $documents)) {
            throw new LogicException('Retrieval inputs changed before downstream validation.');
        }
    }

    public function assertEligible(User $owner, AnalysisRun $run): void
    {
        $this->guard();
        $this->inputs($owner, $run->id);
    }

    private function guard(): void
    {
        if (! app()->environment('testing') || config('file_search.allow_real') !== false
            || config('gemini.allow_real') !== false || ! Http::preventingStrayRequests()
            || Http::createPendingRequest()->isAllowedRequestUrl(self::ENDPOINT)) {
            throw new LogicException('Evidence retrieval requires testing, closed real transport and HTTP fakes.');
        }
    }

    /** @return array{AnalysisRun, RunFileSearch, array<string, array{run_id: int, run_document_id: int, document_id: int, name: string, sha256: string, bytes: string}>} */
    private function inputs(User $owner, int $runId): array
    {
        $run = AnalysisRun::query()->findOrFail($runId);
        Gate::forUser($owner)->authorize('view', $run);
        $preparation = RunFileSearch::query()->findOrFail($runId);
        $integrated = ScientificContext::current();
        if ($integrated !== null) {
            $integrated->assertBound($owner, $run);
        }
        if (($integrated === null && ($run->status !== AnalysisRunStatus::Queued || $run->started_at !== null))
            || $preparation->preparation_status !== FileSearchPreparationStatus::Ready
            || $preparation->cleanup_status !== FileSearchCleanupStatus::NotRequested
            || ! ResourceNames::store($preparation->remote_store_name)
            || $preparation->getAttribute('lease_token') !== null
            || $preparation->getAttribute('error_code') !== null
            || $preparation->providerControl?->getAttribute('pause_code') !== null
            || $preparation->providerControl?->getAttribute('busy_token') !== null
            || $preparation->operations()->where('state', 'prepared')->whereDoesntHave('observations', fn ($query) => $query->whereIn('state', ['confirmed', 'rejected']))->exists()) {
            throw new LogicException('Retrieval requires a prepared, idle store for the queued run.');
        }
        VerificationCheckpoint::assertEvidence($preparation, complete: true);
        $selected = $run->runDocuments()->get();
        if ($selected->count() < 5 || $selected->count() !== $preparation->documents()->count()) {
            throw new LogicException('Incomplete retrieval selection.');
        }
        $documents = [];
        foreach ($selected as $document) {
            $remote = $document->fileSearch;
            if ($document->project_id !== $run->project_id || $remote === null || $remote->run_id !== $run->id
                || $remote->status !== FileSearchDocumentStatus::Active || $remote->getAttribute('error_code') !== null
                || $remote->getAttribute('remote_store_name') !== $preparation->remote_store_name
                || ! ResourceNames::document($remote->getAttribute('remote_document_name'), $preparation->remote_store_name)
                || isset($documents[$remote->getAttribute('remote_document_name')])) {
                throw new LogicException('Invalid retrieval document binding.');
            }
            $original = $document->document;
            if ($original === null || $original->project_id !== $run->project_id || $original->status !== DocumentStatus::Stored
                || $document->size_snapshot > (int) config('documents.max_file_size_kb') * 1024) {
                throw new LogicException('Original document unavailable.');
            }
            $stream = app(DocumentFiles::class)->verifiedStream($original);
            try {
                $bytes = stream_get_contents($stream, $document->size_snapshot + 1);
            } finally {
                fclose($stream);
            }
            if ($bytes === false || strlen($bytes) !== $document->size_snapshot || ! hash_equals($document->sha256_snapshot, hash('sha256', $bytes))) {
                throw new LogicException('Original PDF differs from frozen input.');
            }
            $documents[$remote->getAttribute('remote_document_name')] = ['run_id' => $run->id, 'run_document_id' => $document->id,
                'document_id' => $document->document_id, 'name' => $document->original_name_snapshot,
                'sha256' => $document->sha256_snapshot, 'bytes' => $bytes];
        }

        return [$run, $preparation, $documents];
    }

    /** @param array<string, array{run_id: int, run_document_id: int, document_id: int, name: string, sha256: string, bytes: string}> $documents */
    private function binding(AnalysisRun $run, RunFileSearch $preparation, array $documents): string
    {
        return hash('sha256', json_encode([$run->id, $run->input_fingerprint, $preparation->remote_store_name,
            array_map(static fn ($document) => array_diff_key($document, ['bytes' => true]), $documents)], JSON_THROW_ON_ERROR));
    }
}
