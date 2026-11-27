<?php

namespace App\Services\Comparison;

use App\Models\AnalysisRun;
use App\Models\User;
use App\Services\Analysis\ScientificContext;
use App\Services\Analysis\ScientificResults;
use App\Services\Evidence\SimulatedEvidenceRetrieval;
use App\Services\Extraction\SimulatedP1Extraction;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use LogicException;

/** An in-memory simulation session, never a production orchestrator or importer. */
final class SimulatedP2Comparison
{
    private const ENDPOINT = 'https://generativelanguage.googleapis.com/v1/interactions';

    /** @var list<array<string, mixed>>|null */
    private ?array $p1 = null;

    /** @var array{int, int, string}|null */
    private ?array $session = null;

    /** Obtain P1 internally once. Returned copies cannot mutate or replace the retained inputs.
     * @return list<array<string, mixed>>
     */
    public function prepare(User $owner, AnalysisRun $run, string $model): array
    {
        $this->guard();
        $current = AnalysisRun::query()->findOrFail($run->id);
        Gate::forUser($owner)->authorize('view', $current);
        $session = [$owner->id, $current->id, $model];
        if ($this->p1 !== null) {
            if ($session !== $this->session) {
                throw new LogicException('P2 session cannot be rebound.');
            }
            $this->assertCurrent($owner, $current);

            return $this->p1;
        }
        $inputs = [];
        foreach ($current->runDocuments()->orderBy('id')->get() as $selected) {
            $inputs[] = ScientificContext::current() === null
                ? app(SimulatedP1Extraction::class)->handle($owner, $current, $selected->id, $model)
                : app(ScientificResults::class)->get($owner, $current, 'P1', $selected->id);
        }
        if (count($inputs) < 5) {
            throw new LogicException('P2 requires the complete prepared selection.');
        }
        $this->p1 = $inputs;
        $this->session = $session;
        $this->assertCurrent($owner, $current);

        return $inputs;
    }

    /** @return array<string, mixed> Private result, reusable as a fixture for P3. */
    public function handle(User $owner, AnalysisRun $run, string $model): array
    {
        $inputs = $this->prepare($owner, $run, $model);
        $validator = new P2ResultValidator;
        $context = ['run_id' => $run->id, 'topic' => $run->fresh()->topic_snapshot, 'documents' => []];
        $eligible = 0;
        $hasDeclaredGap = false;
        foreach ($inputs as $document) {
            $facts = array_values(array_filter($document['facts'], fn ($fact) => $fact['assessment'] === 'supported'
                && $fact['accepted_availability'] === 'present'));
            if (in_array('C09', array_column($facts, 'field_code'), true)) {
                $hasDeclaredGap = true;
            }
            if ($facts !== []) {
                $eligible++;
            }
            $context['documents'][] = ['document_ref' => $document['document_ref'], 'p1_result_ref' => $document['id'],
                'coverage' => $document['fields'],
                'availability' => array_values(array_map(fn ($fact) => ['field_code' => $fact['field_code'],
                    'availability' => $fact['accepted_availability']],
                    array_filter($document['facts'], fn ($fact) => $fact['assessment'] === 'supported'))),
                'facts' => array_map(fn ($fact) => ['id' => $fact['id'], 'field_code' => $fact['field_code'],
                    'value' => $fact['accepted_value'], 'evidence_refs' => $fact['evidence_refs']], $facts),
                'evidence' => array_map(fn ($item) => ['id' => $item['id'], 'fragment' => $item['fragment']],
                    $document['evidence'])];
        }
        $request = null;
        $body = null;
        $httpStatus = null;
        $prompt = ScientificContext::prompt('P2', P2Prompt::snapshot());
        if ($eligible < 2 && ! $hasDeclaredGap) {
            $evaluation = $validator->invalid('insufficient_p1_documents');
        } else {
            $request = ['model' => $model, 'store' => false, 'background' => false,
                'system_instruction' => $prompt['instruction'],
                'input' => json_encode($context, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'response_format' => ['type' => 'text', 'mime_type' => 'application/json', 'schema' => $prompt['schema']],
                'generation_config' => ['max_output_tokens' => 8192, 'thinking_level' => 'low']];
            $this->assertCurrent($owner, $run);
            try {
                $response = ScientificContext::post('P2', $request);
                $body = $response->body();
                $httpStatus = $response->status();
                $evaluation = ! $response->successful() ? $validator->invalid('http_failure')
                    : (strlen($body) > 2 * 1024 * 1024 ? $validator->invalid('response_size_limit')
                        : $this->response($body, $model, $inputs, $validator));
            } catch (ConnectionException) {
                $evaluation = $validator->invalid('transport_outcome_unknown');
            }
        }
        $this->assertCurrent($owner, $run);
        $inputHash = hash('sha256', json_encode($inputs, JSON_THROW_ON_ERROR));
        $id = hash('sha256', json_encode([$inputHash, $prompt['content_hash'], $request, $body, $evaluation['error']], JSON_THROW_ON_ERROR));
        foreach ($evaluation['findings'] as $position => &$finding) {
            $finding['id'] = hash('sha256', $id.':'.$position);
            $finding['run_id'] = $run->id;
            $finding['origin'] = 'gemini_p2_simulated';
        }
        unset($finding);

        return ['id' => $id, 'stage' => 'P2', 'schema_version' => 1, 'simulation_only' => true,
            'run_id' => $run->id, 'input_fingerprint' => $inputs[0]['input_fingerprint'],
            'model' => $model, 'prompt' => $prompt, 'p1_results' => $inputs, 'p1_inputs_sha256' => $inputHash,
            'request' => $request, 'request_sha256' => $request === null ? null : hash('sha256', json_encode($request, JSON_THROW_ON_ERROR)),
            'response_body' => $body, 'response_sha256' => $body === null ? null : hash('sha256', $body),
            'http_status' => $httpStatus, 'evaluated_at' => now()->toIso8601String(),
            'scientific_verification' => 'not_performed', 'semantic_review' => 'required', ...$evaluation];
    }

    private function guard(): void
    {
        if (! app()->environment('testing') || config('file_search.allow_real') !== false
            || config('gemini.allow_real') !== false || ! Http::preventingStrayRequests()
            || Http::createPendingRequest()->isAllowedRequestUrl(self::ENDPOINT)) {
            throw new LogicException('P2 requires testing, closed real transport and HTTP fakes.');
        }
    }

    private function assertCurrent(User $owner, AnalysisRun $run): void
    {
        $this->guard();
        foreach ($this->p1 ?? [] as $document) {
            app(SimulatedEvidenceRetrieval::class)->assertCurrent($owner, $run, $document['retrieval']);
        }
    }

    /** @param list<array<string, mixed>> $inputs
     * @return array<string, mixed>
     */
    private function response(string $body, string $model, array $inputs, P2ResultValidator $validator): array
    {
        $response = json_decode($body, true);
        if (! is_array($response) || ! is_string($response['id'] ?? null)
            || preg_match('/\A[a-zA-Z0-9_-]{1,512}\z/', $response['id']) !== 1
            || ($response['model'] ?? null) !== $model
            || ! in_array($response['status'] ?? null, ['completed', 'incomplete', 'failed', 'cancelled', 'in_progress', 'requires_action', 'requires_continuation'], true)) {
            return $validator->invalid('invalid_response_envelope');
        }
        if ($response['status'] !== 'completed') {
            return $validator->invalid('response_not_completed');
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

        return $validator->evaluate($text, $inputs);
    }
}
