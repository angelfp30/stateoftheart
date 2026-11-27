<?php

namespace App\Services\Extraction;

use App\Models\AnalysisRun;
use App\Models\RunDocument;
use App\Models\User;
use App\Services\Analysis\ScientificContext;
use App\Services\Analysis\ScientificResults;
use App\Services\Evidence\SimulatedEvidenceRetrieval;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use LogicException;

/** Per-article P1 simulation. Never starts the production analysis state machine. */
final class SimulatedP1Extraction
{
    private const ENDPOINT = 'https://generativelanguage.googleapis.com/v1/interactions';

    /** @return array<string, mixed> Private structured result including rejected proposals. */
    public function handle(User $owner, AnalysisRun $run, int $runDocumentId, string $model): array
    {
        if (! app()->environment('testing') || config('file_search.allow_real') !== false
            || config('gemini.allow_real') !== false || ! Http::preventingStrayRequests()
            || Http::createPendingRequest()->isAllowedRequestUrl(self::ENDPOINT)) {
            throw new LogicException('P1 requires closed real transport and testing HTTP fakes.');
        }
        $current = AnalysisRun::query()->findOrFail($run->id);
        Gate::forUser($owner)->authorize('view', $current);
        $selected = $current->runDocuments()->whereKey($runDocumentId)->firstOrFail();
        $retriever = app(SimulatedEvidenceRetrieval::class);
        $retrieval = ScientificContext::current() === null
            ? $retriever->handle($owner, $current, self::question($selected), $model)
            : app(ScientificResults::class)->get($owner, $current, 'F2.4', $selected->id);
        // Only this article's complete, attributable observations enter the scientific prompt.
        $evidence = array_values(array_filter($retrieval['items'], fn ($item) => $item['status'] === 'attributable'
            && $item['run_document_id'] === $selected->id && $item['document_id'] === $selected->document_id));
        $validator = new P1ResultValidator;
        $documentRef = 'document:'.$selected->document_id;
        $prompt = ScientificContext::prompt('P1', P1Prompt::snapshot());
        $request = null;
        $body = null;
        $httpStatus = null;
        if ($evidence === []) {
            $evaluation = $validator->invalid('no_attributable_evidence', 'insufficient');
        } else {
            $context = ['run_id' => $current->id, 'topic' => $current->topic_snapshot,
                'run_document_id' => $selected->id, 'document_ref' => $documentRef,
                'metadata' => ['original_name' => $selected->original_name_snapshot],
                'fields' => $prompt['fields'],
                'evidence' => array_map(fn ($item) => ['id' => $item['id'], 'fragment' => $item['fragment']], $evidence)];
            $request = ['model' => $model, 'store' => false, 'background' => false,
                'system_instruction' => $prompt['instruction'],
                'input' => json_encode($context, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'response_format' => ['type' => 'text', 'mime_type' => 'application/json', 'schema' => $prompt['schema']],
                'generation_config' => ['max_output_tokens' => 8192, 'thinking_level' => 'low']];
            $retriever->assertCurrent($owner, $current, $retrieval);
            try {
                // No tools, external sources, credentials, redirects or automatic retries in P1.
                $response = ScientificContext::post('P1', $request);
                $body = $response->body();
                $httpStatus = $response->status();
                $evaluation = ! $response->successful() ? $validator->invalid('http_failure')
                    : (strlen($body) > 2 * 1024 * 1024 ? $validator->invalid('response_size_limit')
                        : $this->response($body, $model, $documentRef, $evidence, $validator));
            } catch (ConnectionException) {
                $evaluation = $validator->invalid('transport_outcome_unknown');
            }
        }
        // Cleanup, revocation of access, or PDF/input changes invalidate results before publication.
        $retriever->assertCurrent($owner, $current, $retrieval);
        $id = hash('sha256', json_encode([$retrieval['id'], $selected->id, $prompt['content_hash'], $request, $body, $evaluation['error']], JSON_THROW_ON_ERROR));
        foreach ($evaluation['facts'] as $position => &$fact) {
            $fact['id'] = hash('sha256', $id.':'.$position);
            $fact['run_id'] = $current->id;
            $fact['run_document_id'] = $selected->id;
            $fact['document_id'] = $selected->document_id;
            $fact['field_code'] = $fact['proposal']['field_code'];
            $fact['evidence_refs'] = $fact['proposal']['evidence_refs'];
        }
        unset($fact);

        return ['id' => $id, 'stage' => 'P1', 'schema_version' => 1, 'simulation_only' => true,
            'run_id' => $current->id, 'run_document_id' => $selected->id, 'document_id' => $selected->document_id,
            'input_fingerprint' => $current->input_fingerprint, 'original_sha256' => $selected->sha256_snapshot,
            'document_ref' => $documentRef, 'model' => $model, 'prompt' => $prompt,
            'retrieval' => $retrieval, 'evidence' => $evidence, 'request' => $request,
            'request_sha256' => $request === null ? null : hash('sha256', json_encode($request, JSON_THROW_ON_ERROR)),
            'response_body' => $body, 'response_sha256' => $body === null ? null : hash('sha256', $body),
            'http_status' => $httpStatus, 'evaluated_at' => now()->toIso8601String(),
            'scientific_verification' => 'not_performed', 'semantic_review' => 'required', ...$evaluation];
    }

    public static function question(RunDocument $selected): string
    {
        return 'Recupera pasajes literales de contexto del estudio, objetivo, metodología, población, muestra, resultados, limitaciones, trabajo futuro y brechas declaradas solo del recurso '.$selected->fileSearch?->getAttribute('remote_document_name').'. No compares artículos ni infieras datos.';
    }

    /** @param list<array<string, mixed>> $evidence
     * @return array<string, mixed>
     */
    private function response(string $body, string $model, string $documentRef, array $evidence, P1ResultValidator $validator): array
    {
        $response = json_decode($body, true);
        if (! is_array($response) || ! is_string($response['id'] ?? null)
            || preg_match('/\A[a-zA-Z0-9_-]{1,512}\z/', $response['id']) !== 1
            || ($response['model'] ?? null) !== $model
            || ! in_array($response['status'] ?? null, ['completed', 'incomplete', 'failed', 'cancelled', 'in_progress', 'requires_action', 'requires_continuation'], true)) {
            return $validator->invalid('invalid_response_envelope');
        }
        if ($response['status'] !== 'completed') {
            return $validator->invalid('response_not_completed', 'insufficient');
        }
        if (($response['tools'] ?? []) !== [] || ! is_array($response['steps'] ?? null) || ! array_is_list($response['steps'])) {
            return $validator->invalid('invalid_response_steps');
        }
        $text = '';
        foreach ($response['steps'] as $step) {
            if (! is_array($step) || ($step['type'] ?? null) !== 'model_output'
                || ! is_array($step['content'] ?? null) || ! array_is_list($step['content'])) {
                return $validator->invalid('invalid_response_steps');
            }
            foreach ($step['content'] as $block) {
                if (! is_array($block) || ($block['type'] ?? null) !== 'text' || ! is_string($block['text'] ?? null)
                    || ($block['annotations'] ?? []) !== []) {
                    return $validator->invalid('invalid_response_content');
                }
                $text .= $block['text'];
            }
        }

        return $validator->evaluate($text, $documentRef, $evidence);
    }
}
