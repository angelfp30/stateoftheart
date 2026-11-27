<?php

namespace App\Services\Writing;

use App\Models\AnalysisRun;
use App\Models\User;
use App\Services\Analysis\ScientificContext;
use App\Services\Analysis\ScientificResults;
use App\Services\Evidence\SimulatedEvidenceRetrieval;
use App\Services\Selection\SimulatedP3Selection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use LogicException;

/** Explicit simulated writing session; never starts production analysis or exports DOCX. */
final class SimulatedP4Writing
{
    private const ENDPOINT = 'https://generativelanguage.googleapis.com/v1/interactions';

    /** @var array<string, mixed>|null */
    private ?array $p3 = null;

    /** @var array<string, mixed>|null */
    private ?array $result = null;

    /** @var array{int, int, string}|null */
    private ?array $session = null;

    /** @return array<string, mixed> Copy of the internally obtained frozen P3 package. */
    public function prepare(User $owner, AnalysisRun $run, string $model): array
    {
        $this->guard();
        $current = AnalysisRun::query()->findOrFail($run->id);
        Gate::forUser($owner)->authorize('view', $current);
        $session = [$owner->id, $current->id, $model];
        if ($this->p3 !== null) {
            if ($this->session !== $session) {
                throw new LogicException('P4 session cannot be rebound.');
            }
            $this->assertCurrent($owner, $current);

            return $this->p3;
        }
        $this->p3 = ScientificContext::current() === null
            ? app(SimulatedP3Selection::class)->handle($owner, $current, $model)
            : app(ScientificResults::class)->get($owner, $current, 'P3');
        $this->session = $session;
        $this->assertCurrent($owner, $current);

        return $this->p3;
    }

    /** @return array<string, mixed> Private draft and exact stable blocks for future P5/P6. */
    public function handle(User $owner, AnalysisRun $run, string $model): array
    {
        $p3 = $this->prepare($owner, $run, $model);
        if ($this->result !== null) {
            return $this->result;
        }
        $validator = new P4ResultValidator;
        $prompt = ScientificContext::prompt('P4', P4Prompt::snapshot());
        $request = null;
        $scope = null;
        $body = null;
        $httpStatus = null;
        if (! $p3['frozen'] || ! $p3['ready_for_p4']) {
            $evaluation = $validator->invalid('p3_not_ready');
        } elseif (! hash_equals($p3['selection_sha256'], hash('sha256', json_encode($p3['selection_snapshot'], JSON_THROW_ON_ERROR)))) {
            throw new LogicException('Frozen P3 selection integrity mismatch.');
        } else {
            $scope = $validator->project($p3);
            $context = ['run_id' => $run->id, 'topic' => $run->fresh()->topic_snapshot,
                'p3_result_ref' => $p3['id'], 'selection_sha256' => $p3['selection_sha256'], ...$scope];
            $request = ['model' => $model, 'store' => false, 'background' => false,
                'system_instruction' => $prompt['instruction'],
                'input' => json_encode($context, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'response_format' => ['type' => 'text', 'mime_type' => 'application/json', 'schema' => $prompt['schema']],
                'generation_config' => ['max_output_tokens' => 16384, 'thinking_level' => 'low']];
            $this->assertCurrent($owner, $run);
            try {
                $response = ScientificContext::post('P4', $request);
                $body = $response->body();
                $httpStatus = $response->status();
                $evaluation = ! $response->successful() ? $validator->invalid('http_failure')
                    : (strlen($body) > 2 * 1024 * 1024 ? $validator->invalid('response_size_limit')
                        : $this->response($body, $model, $scope, $validator));
            } catch (ConnectionException) {
                $evaluation = $validator->invalid('transport_outcome_unknown');
            }
        }
        $this->assertCurrent($owner, $run);
        $inputHash = hash('sha256', json_encode($p3, JSON_THROW_ON_ERROR));
        $id = hash('sha256', json_encode([$inputHash, $prompt['content_hash'], $request, $body, $evaluation['error']], JSON_THROW_ON_ERROR));
        foreach ($evaluation['writing_blocks'] as $position => &$block) {
            $block = ['id' => hash('sha256', $id.':block:'.$position), 'run_id' => $run->id,
                'content_sha256' => hash('sha256', $block['content']),
                'origin' => 'gemini_p4_simulated', ...$block];
        }
        unset($block);
        $this->result = ['id' => $id, 'stage' => 'P4', 'schema_version' => 1, 'simulation_only' => true,
            'run_id' => $run->id, 'input_fingerprint' => $p3['input_fingerprint'], 'model' => $model,
            'p3_result' => $p3, 'p1_p2_p3_inputs_sha256' => $inputHash, 'writing_scope' => $scope, 'prompt' => $prompt,
            'request' => $request, 'request_sha256' => $request === null ? null : hash('sha256', json_encode($request, JSON_THROW_ON_ERROR)),
            'response_body' => $body, 'response_sha256' => $body === null ? null : hash('sha256', $body),
            'http_status' => $httpStatus, 'evaluated_at' => now()->toIso8601String(),
            'blocks_sha256' => hash('sha256', json_encode($evaluation['writing_blocks'], JSON_THROW_ON_ERROR)), ...$evaluation];

        return $this->result;
    }

    private function guard(): void
    {
        if (! app()->environment('testing') || config('file_search.allow_real') !== false
            || config('gemini.allow_real') !== false || ! Http::preventingStrayRequests()
            || Http::createPendingRequest()->isAllowedRequestUrl(self::ENDPOINT)) {
            throw new LogicException('P4 requires testing, closed real transport and HTTP fakes.');
        }
    }

    private function assertCurrent(User $owner, AnalysisRun $run): void
    {
        $this->guard();
        foreach ($this->p3['p2_result']['p1_results'] ?? [] as $document) {
            app(SimulatedEvidenceRetrieval::class)->assertCurrent($owner, $run, $document['retrieval']);
        }
    }

    /** @param array<string, mixed> $scope
     * @return array<string, mixed>
     */
    private function response(string $body, string $model, array $scope, P4ResultValidator $validator): array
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

        return $validator->evaluate($text, $scope);
    }
}
