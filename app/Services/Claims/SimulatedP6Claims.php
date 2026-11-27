<?php

namespace App\Services\Claims;

use App\Models\AnalysisRun;
use App\Models\User;
use App\Services\Analysis\ScientificContext;
use App\Services\Analysis\ScientificResults;
use App\Services\Utilization\SimulatedP5Utilization;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use LogicException;

/** Explicit fake-only session. Retains P1-P5 and the same final P4 blocks for future traceability reports. */
final class SimulatedP6Claims
{
    private const ENDPOINT = 'https://generativelanguage.googleapis.com/v1/interactions';

    /** @var array<string, mixed>|null */
    private ?array $p5 = null;

    /** @var array<string, mixed>|null */
    private ?array $result = null;

    /** @var array{int, int, string}|null */
    private ?array $session = null;

    private ?SimulatedP5Utilization $writer = null;

    /** @return array<string, mixed> Copy of the internally obtained P5; no caller-supplied authority. */
    public function prepare(User $owner, AnalysisRun $run, string $model): array
    {
        $this->guard();
        $current = AnalysisRun::query()->findOrFail($run->id);
        Gate::forUser($owner)->authorize('view', $current);
        $session = [$owner->id, $current->id, $model];
        if ($this->session !== null && $this->session !== $session) {
            throw new LogicException('P6 session cannot be rebound.');
        }
        $this->writer ??= app(SimulatedP5Utilization::class);
        $p5 = ScientificContext::current() === null
            ? $this->writer->handle($owner, $current, $model)
            : app(ScientificResults::class)->get($owner, $current, 'P5');
        ScientificContext::current()?->assertBound($owner, $current);
        if ($this->p5 !== null && $p5 !== $this->p5) {
            throw new LogicException('Frozen P5 input integrity mismatch.');
        }
        $this->p5 = $p5;
        $this->session = $session;
        $this->guard();

        return $p5;
    }

    /** @return array<string, mixed> Proposed atomic claims, never a scientific verdict. */
    public function handle(User $owner, AnalysisRun $run, string $model): array
    {
        $p5 = $this->prepare($owner, $run, $model);
        if ($this->result !== null) {
            return $this->result;
        }
        $validator = new P6ResultValidator;
        $prompt = ScientificContext::prompt('P6', P6Prompt::snapshot());
        $request = null;
        $scope = null;
        $body = null;
        $httpStatus = null;
        if (! $p5['p4_result']['technical_valid']) {
            $evaluation = $validator->invalid('p4_not_ready');
        } elseif (! hash_equals($p5['p1_p2_p3_p4_inputs_sha256'], hash('sha256', json_encode($p5['p4_result'], JSON_THROW_ON_ERROR)))
            || ! hash_equals($p5['blocks_sha256'], hash('sha256', json_encode($p5['p4_result']['writing_blocks'], JSON_THROW_ON_ERROR)))) {
            throw new LogicException('Frozen P5 inputs or P4 blocks integrity mismatch.');
        } else {
            $scope = $validator->project($p5);
            $context = ['run_id' => $run->id, 'topic' => $run->fresh()->topic_snapshot, ...$scope];
            $request = ['model' => $model, 'store' => false, 'background' => false,
                'system_instruction' => $prompt['instruction'],
                'input' => json_encode($context, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'response_format' => ['type' => 'text', 'mime_type' => 'application/json', 'schema' => $prompt['schema']],
                'generation_config' => ['max_output_tokens' => 16384, 'thinking_level' => 'low']];
            $this->prepare($owner, $run, $model);
            try {
                $response = ScientificContext::post('P6', $request);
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
        $inputHash = hash('sha256', json_encode($p5, JSON_THROW_ON_ERROR));
        $id = hash('sha256', json_encode([$inputHash, $prompt['content_hash'], $request, $body, $evaluation['error']], JSON_THROW_ON_ERROR));
        foreach ($evaluation['claims'] as $position => &$claim) {
            $claim = ['id' => hash('sha256', $id.':claim:'.$position), 'run_id' => $run->id,
                'origin' => 'gemini_p6_simulated', ...$claim];
        }
        unset($claim);
        $this->result = ['id' => $id, 'stage' => 'P6', 'schema_version' => 1, 'simulation_only' => true,
            'run_id' => $run->id, 'model' => $model, 'p5_result' => $p5, 'p1_p2_p3_p4_p5_inputs_sha256' => $inputHash,
            'blocks_sha256' => $p5['blocks_sha256'], 'claim_scope' => $scope, 'prompt' => $prompt,
            'request' => $request, 'request_sha256' => $request === null ? null : hash('sha256', json_encode($request, JSON_THROW_ON_ERROR)),
            'response_body' => $body, 'response_sha256' => $body === null ? null : hash('sha256', $body),
            'http_status' => $httpStatus, 'evaluated_at' => now()->toIso8601String(),
            'claims_sha256' => hash('sha256', json_encode($evaluation['claims'], JSON_THROW_ON_ERROR)), ...$evaluation];

        return $this->result;
    }

    private function guard(): void
    {
        if (! app()->environment('testing') || config('file_search.allow_real') !== false
            || config('gemini.allow_real') !== false || ! Http::preventingStrayRequests()
            || Http::createPendingRequest()->isAllowedRequestUrl(self::ENDPOINT)) {
            throw new LogicException('P6 requires testing, closed real transport and HTTP fakes.');
        }
    }

    /** @param array<string, mixed> $scope
     * @return array<string, mixed>
     */
    private function response(string $body, string $model, array $scope, P6ResultValidator $validator): array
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
