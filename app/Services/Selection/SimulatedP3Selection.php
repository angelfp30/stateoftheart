<?php

namespace App\Services\Selection;

use App\Models\AnalysisRun;
use App\Models\User;
use App\Services\Analysis\ScientificContext;
use App\Services\Analysis\ScientificResults;
use App\Services\Comparison\SimulatedP2Comparison;
use App\Services\Evidence\SimulatedEvidenceRetrieval;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use LogicException;

/** Private, immutable simulation session. No production state transitions or imports. */
final class SimulatedP3Selection
{
    private const ENDPOINT = 'https://generativelanguage.googleapis.com/v1/interactions';

    /** @var array<string, mixed>|null */
    private ?array $p2 = null;

    /** @var array<string, mixed>|null */
    private ?array $result = null;

    /** @var array{int, int, string}|null */
    private ?array $session = null;

    /** @return array<string, mixed> Copy of internally obtained original P1/P2. */
    public function prepare(User $owner, AnalysisRun $run, string $model): array
    {
        $this->guard();
        $current = AnalysisRun::query()->findOrFail($run->id);
        Gate::forUser($owner)->authorize('view', $current);
        $session = [$owner->id, $current->id, $model];
        if ($this->p2 !== null) {
            if ($session !== $this->session) {
                throw new LogicException('P3 session cannot be rebound.');
            }
            $this->assertCurrent($owner, $current);

            return $this->p2;
        }
        $this->p2 = ScientificContext::current() === null
            ? app(SimulatedP2Comparison::class)->handle($owner, $current, $model)
            : app(ScientificResults::class)->get($owner, $current, 'P2');
        $this->session = $session;
        $this->assertCurrent($owner, $current);

        return $this->p2;
    }

    /** @return array<string, mixed> Frozen decisions and planning data, never writing blocks. */
    public function handle(User $owner, AnalysisRun $run, string $model): array
    {
        $p2 = $this->prepare($owner, $run, $model);
        if ($this->result !== null) {
            return $this->result;
        }
        $validator = new P3ResultValidator;
        $prompt = ScientificContext::prompt('P3', P3Prompt::snapshot());
        $request = null;
        $body = null;
        $httpStatus = null;
        if (! $p2['schema_valid']) {
            $evaluation = $validator->invalid('invalid_p2_input');
        } else {
            $documents = [];
            foreach ($p2['p1_results'] as $document) {
                $documents[] = ['document_ref' => $document['document_ref'], 'coverage' => $document['fields'],
                    'facts' => $document['facts'],
                    'evidence' => array_map(fn ($item) => ['id' => $item['id'], 'fragment' => $item['fragment']], $document['evidence'])];
            }
            $context = ['run_id' => $run->id, 'topic' => $run->fresh()->topic_snapshot,
                'p2_result_ref' => $p2['id'], 'documents' => $documents, 'findings' => $p2['findings'],
                'conditions' => ['comparative_axis_min_documents' => 2, 'no_writing' => true,
                    'scientific_verification' => 'not_performed', 'semantic_review' => 'required']];
            $request = ['model' => $model, 'store' => false, 'background' => false,
                'system_instruction' => $prompt['instruction'], 'input' => json_encode($context, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'response_format' => ['type' => 'text', 'mime_type' => 'application/json', 'schema' => $prompt['schema']],
                'generation_config' => ['max_output_tokens' => 16384, 'thinking_level' => 'low']];
            $this->assertCurrent($owner, $run);
            try {
                $response = ScientificContext::post('P3', $request);
                $body = $response->body();
                $httpStatus = $response->status();
                $evaluation = ! $response->successful() ? $validator->invalid('http_failure')
                    : (strlen($body) > 2 * 1024 * 1024 ? $validator->invalid('response_size_limit')
                        : $this->response($body, $model, $p2, $validator));
            } catch (ConnectionException) {
                $evaluation = $validator->invalid('transport_outcome_unknown');
            }
        }
        $this->assertCurrent($owner, $run);
        $inputHash = hash('sha256', json_encode($p2, JSON_THROW_ON_ERROR));
        $id = hash('sha256', json_encode([$inputHash, $prompt['content_hash'], $request, $body, $evaluation['error']], JSON_THROW_ON_ERROR));
        $axes = [];
        foreach ($evaluation['selection_snapshot']['axes'] ?? [] as $position => $axis) {
            $axes[] = ['id' => hash('sha256', $id.':axis:'.$position), 'run_id' => $run->id, ...$axis];
        }
        $this->result = ['id' => $id, 'stage' => 'P3', 'schema_version' => 1, 'simulation_only' => true,
            'run_id' => $run->id, 'input_fingerprint' => $p2['input_fingerprint'], 'model' => $model,
            'p2_result' => $p2, 'p1_p2_inputs_sha256' => $inputHash, 'prompt' => $prompt,
            'request' => $request, 'request_sha256' => $request === null ? null : hash('sha256', json_encode($request, JSON_THROW_ON_ERROR)),
            'response_body' => $body, 'response_sha256' => $body === null ? null : hash('sha256', $body),
            'http_status' => $httpStatus, 'evaluated_at' => now()->toIso8601String(),
            'origin' => 'gemini_p3_simulated', 'planned_axes' => $axes, ...$evaluation];

        return $this->result;
    }

    private function guard(): void
    {
        if (! app()->environment('testing') || config('file_search.allow_real') !== false
            || config('gemini.allow_real') !== false || ! Http::preventingStrayRequests()
            || Http::createPendingRequest()->isAllowedRequestUrl(self::ENDPOINT)) {
            throw new LogicException('P3 requires testing, closed real transport and HTTP fakes.');
        }
    }

    private function assertCurrent(User $owner, AnalysisRun $run): void
    {
        $this->guard();
        foreach ($this->p2['p1_results'] ?? [] as $document) {
            app(SimulatedEvidenceRetrieval::class)->assertCurrent($owner, $run, $document['retrieval']);
        }
    }

    /** @param array<string, mixed> $p2
     * @return array<string, mixed>
     */
    private function response(string $body, string $model, array $p2, P3ResultValidator $validator): array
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

        return $validator->evaluate($text, $p2);
    }
}
