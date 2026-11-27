<?php

namespace App\Services\Utilization;

use App\Models\AnalysisRun;
use App\Models\User;
use App\Services\Analysis\ScientificContext;
use App\Services\Analysis\ScientificResults;
use App\Services\Writing\SimulatedP4Writing;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use LogicException;

/** Explicit fake-only session. Keeps the same frozen P4 package available to future P6. */
final class SimulatedP5Utilization
{
    private const ENDPOINT = 'https://generativelanguage.googleapis.com/v1/interactions';

    /** @var array<string, mixed>|null */
    private ?array $p4 = null;

    /** @var array<string, mixed>|null */
    private ?array $result = null;

    /** @var array{int, int, string}|null */
    private ?array $session = null;

    private ?SimulatedP4Writing $writer = null;

    /** @return array<string, mixed> Copy of the internally obtained P4; no caller-supplied authority. */
    public function prepare(User $owner, AnalysisRun $run, string $model): array
    {
        $this->guard();
        $current = AnalysisRun::query()->findOrFail($run->id);
        Gate::forUser($owner)->authorize('view', $current);
        $session = [$owner->id, $current->id, $model];
        if ($this->session !== null && $this->session !== $session) {
            throw new LogicException('P5 session cannot be rebound.');
        }
        $this->writer ??= app(SimulatedP4Writing::class);
        $p4 = ScientificContext::current() === null
            ? $this->writer->handle($owner, $current, $model)
            : app(ScientificResults::class)->get($owner, $current, 'P4');
        ScientificContext::current()?->assertBound($owner, $current);
        if ($this->p4 !== null && $p4 !== $this->p4) {
            throw new LogicException('Frozen P4 input integrity mismatch.');
        }
        $this->p4 = $p4;
        $this->session = $session;
        $this->guard();

        return $p4;
    }

    /** @return array<string, mixed> Proposed usage annotations, never a scientific verdict. */
    public function handle(User $owner, AnalysisRun $run, string $model): array
    {
        $p4 = $this->prepare($owner, $run, $model);
        if ($this->result !== null) {
            return $this->result;
        }
        $validator = new P5ResultValidator;
        $prompt = ScientificContext::prompt('P5', P5Prompt::snapshot());
        $request = null;
        $scope = null;
        $body = null;
        $httpStatus = null;
        if (! $p4['technical_valid'] || ! $p4['p3_result']['frozen'] || ! $p4['p3_result']['ready_for_p4']) {
            $evaluation = $validator->invalid('p4_not_ready');
        } elseif (! hash_equals($p4['blocks_sha256'], hash('sha256', json_encode($p4['writing_blocks'], JSON_THROW_ON_ERROR)))
            || ! hash_equals($p4['p1_p2_p3_inputs_sha256'], hash('sha256', json_encode($p4['p3_result'], JSON_THROW_ON_ERROR)))) {
            throw new LogicException('Frozen P4 blocks or upstream inputs integrity mismatch.');
        } else {
            $scope = $validator->project($p4);
            $context = ['run_id' => $run->id, 'topic' => $run->fresh()->topic_snapshot, ...$scope];
            $request = ['model' => $model, 'store' => false, 'background' => false,
                'system_instruction' => $prompt['instruction'],
                'input' => json_encode($context, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'response_format' => ['type' => 'text', 'mime_type' => 'application/json', 'schema' => $prompt['schema']],
                'generation_config' => ['max_output_tokens' => 16384, 'thinking_level' => 'low']];
            $this->prepare($owner, $run, $model);
            try {
                $response = ScientificContext::post('P5', $request);
                $body = $response->body();
                $httpStatus = $response->status();
                $evaluation = ! $response->successful() ? $validator->invalid('http_failure')
                    : (strlen($body) > 2 * 1024 * 1024 ? $validator->invalid('response_size_limit')
                        : $this->response($body, $model, $scope, $validator));
            } catch (ConnectionException) {
                $evaluation = $validator->invalid('transport_outcome_unknown');
            }
        }
        $this->prepare($owner, $run, $model);
        $inputHash = hash('sha256', json_encode($p4, JSON_THROW_ON_ERROR));
        $id = hash('sha256', json_encode([$inputHash, $prompt['content_hash'], $request, $body, $evaluation['error']], JSON_THROW_ON_ERROR));
        foreach ($evaluation['usage_matches'] as $position => &$match) {
            $match = ['id' => hash('sha256', $id.':match:'.$position), 'run_id' => $run->id,
                'origin' => 'gemini_p5_simulated', ...$match];
        }
        unset($match);
        $this->result = ['id' => $id, 'stage' => 'P5', 'schema_version' => 1, 'simulation_only' => true,
            'run_id' => $run->id, 'model' => $model, 'p4_result' => $p4, 'p1_p2_p3_p4_inputs_sha256' => $inputHash,
            'blocks_sha256' => $p4['blocks_sha256'], 'usage_scope' => $scope, 'prompt' => $prompt,
            'request' => $request, 'request_sha256' => $request === null ? null : hash('sha256', json_encode($request, JSON_THROW_ON_ERROR)),
            'response_body' => $body, 'response_sha256' => $body === null ? null : hash('sha256', $body),
            'http_status' => $httpStatus, 'evaluated_at' => now()->toIso8601String(),
            'matches_sha256' => hash('sha256', json_encode($evaluation['usage_matches'], JSON_THROW_ON_ERROR)), ...$evaluation];

        return $this->result;
    }

    private function guard(): void
    {
        if (! app()->environment('testing') || config('file_search.allow_real') !== false
            || config('gemini.allow_real') !== false || ! Http::preventingStrayRequests()
            || Http::createPendingRequest()->isAllowedRequestUrl(self::ENDPOINT)) {
            throw new LogicException('P5 requires testing, closed real transport and HTTP fakes.');
        }
    }

    /** @param array<string, mixed> $scope
     * @return array<string, mixed>
     */
    private function response(string $body, string $model, array $scope, P5ResultValidator $validator): array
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
