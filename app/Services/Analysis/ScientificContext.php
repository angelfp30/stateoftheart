<?php

namespace App\Services\Analysis;

use App\Enums\AnalysisRunStatus;
use App\Models\AnalysisRun;
use App\Models\RunScientificProcessing;
use App\Models\RunStage;
use App\Models\User;
use App\Services\FileSearch\FileSearchCoordinationException;
use App\Services\FileSearch\FileSearchProviderLock;
use App\Services\FileSearch\FileSearchTrial;
use App\Services\Gemini\InteractionResponse;
use App\Services\Gemini\ScientificClient;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;

/** Process-local claim, installed only while advancing one admitted testing unit. */
final class ScientificContext
{
    public function __construct(public readonly int $runId, public readonly int $stageId, public readonly int $generation, public readonly string $token) {}

    public static function current(): ?self
    {
        return app()->bound(self::class) ? app(self::class) : null;
    }

    /** @return array<string,mixed> */
    public function snapshot(): array
    {
        return ScientificProfile::forProcessing(RunScientificProcessing::query()->findOrFail($this->runId));
    }

    /** @param array<string,mixed> $default
     * @return array<string,mixed>
     */
    public static function prompt(string $stage, array $default): array
    {
        return self::current()?->snapshot()['prompts'][$stage] ?? $default;
    }

    /** @return array<string,mixed> */
    public static function provenance(): array
    {
        return self::current() === null ? ['simulation_only' => true] : ScientificProfile::provenance(self::current()->snapshot());
    }

    /** @return array<string,mixed> */
    public static function generation(string $stage, int $legacyTokens): array
    {
        $snapshot = self::current()?->snapshot();

        return $snapshot !== null && ScientificProfile::provider($snapshot)
            ? [...$snapshot['generation'], 'max_output_tokens' => $snapshot['max_output_tokens'][$stage]]
            : ['max_output_tokens' => $legacyTokens, 'thinking_level' => 'low'];
    }

    /** @return array<string,mixed>|null */
    public static function decode(#[\SensitiveParameter] string $body, string $model, bool $retrieval = false): ?array
    {
        $snapshot = self::current()?->snapshot();
        if ($snapshot !== null && ScientificProfile::provider($snapshot)) {
            $response = InteractionResponse::decode($body, $snapshot['accepted_response_models'], $retrieval);

            // The requested identity remains frozen; the original returned model is in the receipt.
            return $response === null ? null : [...$response, 'model' => $model];
        }
        $response = json_decode($body, true);

        return is_array($response) ? $response : null;
    }

    public function assertBound(User $owner, AnalysisRun $run): void
    {
        ScientificProfile::guard();
        $processing = RunScientificProcessing::query()->findOrFail($this->runId);
        $this->owned($processing, $run->fresh());
        if ($run->id !== $this->runId || $owner->id !== $processing->requested_by_user_id) {
            throw new ScientificFailure('claim_identity');
        }
        Gate::forUser($owner)->authorize('transition', $run->fresh());
    }

    private function owned(RunScientificProcessing $processing, AnalysisRun $run): void
    {
        ScientificProfile::guard();
        app(FileSearchProviderLock::class)->assertCurrentProcess((string) $processing->snapshot['provider_project_key']);
        if (! hash_equals($processing->fingerprint, ScientificProfile::fingerprint($processing->snapshot))) {
            throw new ScientificFailure('snapshot_integrity');
        }
        ScientificProfile::assertCompatible(ScientificProfile::forProcessing($processing));
        if (($processing->snapshot['authorization_ref'] ?? null) !== null) {
            app(FileSearchTrial::class)->assertScience($processing->snapshot, publication: true);
        }
        if ($processing->status !== 'active' || $processing->revoked_at !== null || $processing->generation !== $this->generation
            || $processing->lease_token !== $this->token || $processing->lease_expires_at?->lte(now())
            || $processing->deadline_at?->lte(now()) || $run->status !== AnalysisRunStatus::Running
            || $run->project->user_id !== $processing->requested_by_user_id
            || $run->input_fingerprint !== $processing->snapshot['input_fingerprint']) {
            throw new ScientificFailure('lease_lost');
        }
        Gate::forUser($run->project->user)->authorize('transition', $run);
    }

    /** @param array<string,mixed> $request */
    public static function post(string $stage, #[\SensitiveParameter] array $request): Response
    {
        ScientificProfile::guard();
        $context = self::current();
        if ($context !== null) {
            return $context->send($stage, $request);
        }

        if (app(FileSearchTrial::class)->signed()) {
            throw new ScientificFailure('scientific_claim_required');
        }

        return Http::acceptJson()->connectTimeout(5)->timeout(15)->withOptions(['allow_redirects' => false])->post(ScientificProfile::ENDPOINT, $request);
    }

    /** @param array<string,mixed> $request */
    private function send(string $stage, #[\SensitiveParameter] array $request): Response
    {
        app(ScientificProcessing::class)->independent();
        $body = json_encode($request, JSON_THROW_ON_ERROR);
        ScientificPayloadSafety::check($body, 'request_admission', runId: $this->runId, stageId: $this->stageId);
        $recorded = app(ScientificProcessing::class)->locked($this->runId, function ($run, $preparation, $processing) use ($stage, $request, $body) {
            if ($processing === null) {
                throw new ScientificFailure('admission_missing');
            }
            $this->owned($processing, $run);
            $row = RunStage::query()->whereKey($this->stageId)->lockForUpdate()->firstOrFail();
            if ($row->run_id !== $run->id || $row->stage !== $stage || $request['model'] !== $processing->snapshot['model']) {
                throw new ScientificFailure('claim_identity');
            }
            $limits = $processing->snapshot['limits'];
            if (strlen($body) > $limits['request_bytes']) {
                throw new ScientificFailure('scientific_request_budget');
            }
            if ($row->request_body !== null && $row->request_body !== $body) {
                throw new ScientificFailure('frozen_request_mismatch');
            }
            if ($row->state === 'response_recorded') {
                $decoded = base64_decode((string) $row->response_body, true);
                if ($decoded === false || ! hash_equals((string) $row->response_sha256, hash('sha256', $decoded))) {
                    throw new ScientificFailure('response_integrity');
                }

                return new Response(new PsrResponse((int) $row->http_status, [], $decoded));
            }
            if (! in_array($row->state, ['pending', 'prepared'], true)) {
                throw new ScientificFailure('request_already_sent');
            }
            if ($row->state === 'pending') {
                $dependencies = RunStage::query()->where('run_id', $run->id)->where('position', '<', $row->position)->orderBy('position')->get();
                if ($dependencies->contains(fn ($dependency) => $dependency->state !== 'completed'
                    && ! ($stage === 'P6' && $dependency->stage === 'P5' && in_array($dependency->state, ['failed', 'uncertain'], true)))) {
                    throw new ScientificFailure('dependency_incomplete');
                }
                $row->forceFill(['state' => 'prepared', 'request_body' => $body, 'request_sha256' => hash('sha256', $body),
                    'dependencies' => $dependencies->map(fn ($dependency) => ['id' => $dependency->id, 'sha256' => $dependency->result_sha256,
                        'observation_sha256' => ScientificResults::observationHash($dependency)])->all()]);
                $bytes = $this->bytes($row);
                if ($processing->input_bytes + strlen($body) > $limits['input_bytes']
                    || $processing->persisted_bytes + $bytes + (int) ceil($limits['response_bytes'] / 3) * 4 > $limits['persisted_bytes']) {
                    throw new ScientificFailure('scientific_byte_budget');
                }
                $row->persisted_bytes = $bytes;
                $row->save();
                $processing->forceFill(['input_bytes' => $processing->input_bytes + strlen($body),
                    'persisted_bytes' => $processing->persisted_bytes + $bytes])->save();
            }

            return null;
        });
        if ($recorded !== null) {
            return $recorded;
        }
        app(ScientificProcessing::class)->locked($this->runId, function ($run, $preparation, $processing) use ($request): void {
            if ($processing === null) {
                throw new ScientificFailure('admission_missing');
            }
            $this->owned($processing, $run);
            $row = RunStage::query()->whereKey($this->stageId)->lockForUpdate()->firstOrFail();
            $limits = $processing->snapshot['limits'];
            $tokens = $request['generation_config']['max_output_tokens'];
            $receiptReserve = ScientificProfile::provider($processing->snapshot) ? ScientificReceipt::reservation($processing->snapshot) : 0;
            if ($processing->persisted_bytes + $receiptReserve + (int) ceil($limits['response_bytes'] / 3) * 4 > $limits['persisted_bytes']) {
                throw new ScientificFailure('scientific_byte_budget');
            }
            if ($row->state !== 'prepared' || $processing->requests_reserved + 1 > $limits['requests']
                || $processing->output_tokens_reserved + $tokens > $limits['output_tokens']) {
                throw new ScientificFailure('scientific_request_budget');
            }
            $row->forceFill(['state' => 'sending', 'sending_at' => now()])->save();
            $processing->forceFill(['requests_reserved' => $processing->requests_reserved + 1,
                'output_tokens_reserved' => $processing->output_tokens_reserved + $tokens,
                'persisted_bytes' => $processing->persisted_bytes + $receiptReserve])->save();
        });
        // No database transaction or row lock survives this boundary.
        if (DB::transactionLevel() !== 0) {
            throw new ScientificFailure('http_transaction_forbidden');
        }
        $limits = $this->snapshot()['limits'];
        $response = ScientificProfile::provider($this->snapshot())
            ? app(ScientificClient::class)->post($request, $this->snapshot())
            : Http::acceptJson()->connectTimeout($limits['connect_seconds'])->timeout($limits['http_seconds'])
                ->withOptions(['allow_redirects' => false])->post(ScientificProfile::ENDPOINT, $request);
        $raw = $response->body();
        $error = null;
        if (strlen($raw) > $limits['response_bytes']) {
            $error = 'scientific_response_budget';
        }
        try {
            ScientificPayloadSafety::check($raw, 'http_response', $response->status(), $this->runId, $this->stageId, $this->snapshot(), $stage === 'F2.4');
        } catch (ScientificFailure) {
            $error = 'sensitive_payload_rejected';
        }
        if ($error === null && ScientificProfile::provider($this->snapshot())) {
            $eligible = true;
            try {
                $this->owned(RunScientificProcessing::query()->findOrFail($this->runId), AnalysisRun::query()->findOrFail($this->runId));
            } catch (ScientificFailure|FileSearchCoordinationException) {
                $eligible = false;
            }
            // Durable independently of the publication fence. At most one pre-reserved receipt.
            app(ScientificReceipt::class)->record($this, $response, $eligible);
        }
        app(ScientificProcessing::class)->locked($this->runId, function ($run, $preparation, $processing) use ($raw, $response, $error): void {
            if ($processing === null) {
                throw new ScientificFailure('admission_missing');
            }
            $this->owned($processing, $run);
            $row = RunStage::query()->whereKey($this->stageId)->lockForUpdate()->firstOrFail();
            if ($row->state !== 'sending') {
                throw new ScientificFailure('request_state_changed');
            }
            $before = $row->persisted_bytes;
            $row->forceFill(['state' => $error === null ? 'response_recorded' : 'failed', 'error_code' => $error,
                'response_body' => $error === null ? base64_encode($raw) : null, 'response_sha256' => hash('sha256', $raw), 'http_status' => $response->status()]);
            $bytes = $this->bytes($row);
            if ($processing->persisted_bytes + $bytes - $before > $processing->snapshot['limits']['persisted_bytes']) {
                throw new ScientificFailure('scientific_byte_budget');
            }
            $row->persisted_bytes = $bytes;
            $row->save();
            $processing->forceFill(['persisted_bytes' => $processing->persisted_bytes + $bytes - $before])->save();
        });
        if ($error !== null) {
            throw new ScientificFailure($error);
        }

        return $response;
    }

    /** @param array<string,mixed> $result */
    public function complete(#[\SensitiveParameter] array $result): void
    {
        $snapshot = $this->snapshot();
        if (ScientificProfile::provider($snapshot)) {
            $processing = RunScientificProcessing::query()->findOrFail($this->runId);
            $row = RunStage::query()->findOrFail($this->stageId);
            $receipt = app(ScientificReceipt::class)->read($processing, $row);
            $result = [...$result, ...ScientificProfile::provenance($snapshot), 'provider' => $receipt['provider'] ?? null];
            if (isset($result['origin'])) {
                $result['origin'] = 'gemini_'.strtolower($row->stage).'_'.$snapshot['transport'];
            }
        }
        unset($result['retrieval'],$result['p1_results'],$result['p2_result'],$result['p3_result'],$result['p4_result'],$result['p5_result'],$result['request'],$result['response_body']);
        $body = json_encode($result, JSON_THROW_ON_ERROR);
        ScientificPayloadSafety::check($body, 'result_persistence', runId: $this->runId, stageId: $this->stageId);
        app(ScientificProcessing::class)->locked($this->runId, function ($run, $preparation, $processing) use ($result, $body): void {
            if ($processing === null) {
                throw new ScientificFailure('admission_missing');
            }
            $this->owned($processing, $run);
            if ($preparation->cleanup_status->value !== 'not_requested') {
                throw new ScientificFailure('cleanup_started');
            }
            $row = RunStage::query()->whereKey($this->stageId)->lockForUpdate()->firstOrFail();
            if (! in_array($row->state, ['pending', 'response_recorded'], true)) {
                throw new ScientificFailure('result_state_changed');
            }
            $error = $result['error'] ?? null;
            if ($error === 'no_attributable_evidence') {
                $error = null;
            }
            if ($row->stage === 'P3' && ! ($result['ready_for_p4'] ?? false)) {
                $error ??= 'insufficient_plan';
            }
            if ($row->stage === 'P4' && ! ($result['technical_valid'] ?? false)) {
                $error ??= 'invalid_writing';
            }
            if (in_array($row->stage, ['P5', 'P6'], true) && ! ($result['technical_valid'] ?? false)) {
                $error ??= 'invalid_traceability';
            }
            app(ScientificProcessing::class)->assertReady($preparation);
            foreach ($row->dependencies ?? [] as $dependency) {
                $source = RunStage::query()->where('run_id', $run->id)->whereKey($dependency['id'])->firstOrFail();
                ScientificResults::assertDependency($source, $dependency, $row->stage === 'P6');
            }
            $before = $row->persisted_bytes;
            $row->forceFill(['state' => $error === null ? 'completed' : 'failed', 'error_code' => $error,
                'result_body' => $body, 'result_sha256' => hash('sha256', $body), 'completed_at' => now()]);
            if ($row->dependencies === null) {
                $row->dependencies = RunStage::query()->where('run_id', $run->id)->where('position', '<', $row->position)->orderBy('position')->get()
                    ->map(fn ($dependency) => ['id' => $dependency->id, 'sha256' => $dependency->result_sha256,
                        'observation_sha256' => ScientificResults::observationHash($dependency)])->all();
            }
            $bytes = $this->bytes($row);
            if ($processing->persisted_bytes + $bytes - $before > $processing->snapshot['limits']['persisted_bytes']) {
                throw new ScientificFailure('scientific_byte_budget');
            }
            $row->persisted_bytes = $bytes;
            $row->save();
            $processing->persisted_bytes += $bytes - $before;
            if ($error !== null && $row->stage !== 'P5') {
                app(ScientificProcessing::class)->failLocked($run, $processing, $error);

                return;
            }
            app(ScientificProcessing::class)->afterUnitLocked($run, $processing, $row);
        });
    }

    public function assertCompletion(AnalysisRun $run): void
    {
        if (DB::transactionLevel() === 0 || $run->id !== $this->runId) {
            throw new ScientificFailure('completion_context_required');
        }
        $processing = RunScientificProcessing::query()->findOrFail($run->id);
        $this->owned($processing, $run->fresh());
        ScientificProfile::assertCompatible(ScientificProfile::forProcessing($processing));
        $stages = RunStage::query()->where('run_id', $run->id)->orderBy('position')->get();
        if ($stages->count() !== 2 * $processing->snapshot['documents'] + 5
            || $stages->contains(fn ($stage) => $stage->state !== 'completed')
            || RunStage::query()->findOrFail($this->stageId)->stage !== 'P6') {
            throw new ScientificFailure('mandatory_results_incomplete');
        }
        $p6 = app(ScientificResults::class)->get($run->project->user, $run, 'P6');
        if (! ($p6['technical_valid'] ?? false) || ! ($p6['p5_result']['technical_valid'] ?? false)
            || ! ($p6['p5_result']['p4_result']['technical_valid'] ?? false)
            || $p6['blocks_sha256'] !== $p6['p5_result']['blocks_sha256']
            || $p6['blocks_sha256'] !== $p6['p5_result']['p4_result']['blocks_sha256']) {
            throw new ScientificFailure('mandatory_results_incomplete');
        }
    }

    private function bytes(RunStage $row): int
    {
        return strlen($row->request_body ?? '') + strlen($row->response_body ?? '') + strlen($row->result_body ?? '')
            + strlen(json_encode($row->dependencies ?? [], JSON_THROW_ON_ERROR));
    }
}
