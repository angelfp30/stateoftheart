<?php

namespace App\Services\Analysis;

use App\Enums\AnalysisRunStatus;
use App\Models\AnalysisRun;
use App\Models\RunScientificProcessing;
use App\Models\RunStage;
use App\Models\User;
use App\Services\FileSearch\FileSearchProviderLock;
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
        return RunScientificProcessing::query()->findOrFail($this->runId)->snapshot;
    }

    /** @param array<string,mixed> $default
     * @return array<string,mixed>
     */
    public static function prompt(string $stage, array $default): array
    {
        return self::current()?->snapshot()['prompts'][$stage] ?? $default;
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
    public static function post(string $stage, array $request): Response
    {
        ScientificProfile::guard();
        $context = self::current();
        if ($context !== null) {
            return $context->send($stage, $request);
        }

        return Http::acceptJson()->connectTimeout(5)->timeout(15)->withOptions(['allow_redirects' => false])->post(ScientificProfile::ENDPOINT, $request);
    }

    /** @param array<string,mixed> $request */
    private function send(string $stage, array $request): Response
    {
        app(ScientificProcessing::class)->independent();
        $body = json_encode($request, JSON_THROW_ON_ERROR);
        ScientificProfile::safe($body);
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
                if ($dependencies->contains(fn ($dependency) => $dependency->state !== 'completed')) {
                    throw new ScientificFailure('dependency_incomplete');
                }
                $row->forceFill(['state' => 'prepared', 'request_body' => $body, 'request_sha256' => hash('sha256', $body),
                    'dependencies' => $dependencies->map(fn ($dependency) => ['id' => $dependency->id, 'sha256' => $dependency->result_sha256])->all()]);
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
            if ($row->state !== 'prepared' || $processing->requests_reserved + 1 > $limits['requests']
                || $processing->output_tokens_reserved + $tokens > $limits['output_tokens']) {
                throw new ScientificFailure('scientific_request_budget');
            }
            $row->forceFill(['state' => 'sending', 'sending_at' => now()])->save();
            $processing->forceFill(['requests_reserved' => $processing->requests_reserved + 1,
                'output_tokens_reserved' => $processing->output_tokens_reserved + $tokens])->save();
        });
        // No database transaction or row lock survives this boundary.
        if (DB::transactionLevel() !== 0) {
            throw new ScientificFailure('http_transaction_forbidden');
        }
        $limits = $this->snapshot()['limits'];
        $response = Http::acceptJson()->connectTimeout($limits['connect_seconds'])->timeout($limits['http_seconds'])
            ->withOptions(['allow_redirects' => false])->post(ScientificProfile::ENDPOINT, $request);
        $raw = $response->body();
        $error = null;
        if (strlen($raw) > $limits['response_bytes']) {
            $error = 'scientific_response_budget';
        }
        try {
            ScientificProfile::safe($raw);
        } catch (ScientificFailure) {
            $error = 'sensitive_payload_rejected';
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
    public function complete(array $result): void
    {
        unset($result['retrieval'],$result['p1_results'],$result['p2_result'],$result['p3_result'],$result['request'],$result['response_body']);
        $body = json_encode($result, JSON_THROW_ON_ERROR);
        ScientificProfile::safe($body);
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
            app(ScientificProcessing::class)->assertReady($preparation);
            foreach ($row->dependencies ?? [] as $dependency) {
                $source = RunStage::query()->where('run_id', $run->id)->whereKey($dependency['id'])->firstOrFail();
                if ($source->state !== 'completed' || $source->result_sha256 !== $dependency['sha256']
                    || ! hash_equals((string) $source->result_sha256, hash('sha256', (string) $source->result_body))) {
                    throw new ScientificFailure('dependency_integrity');
                }
            }
            $before = $row->persisted_bytes;
            $row->forceFill(['state' => $error === null ? 'completed' : 'failed', 'error_code' => $error,
                'result_body' => $body, 'result_sha256' => hash('sha256', $body), 'completed_at' => now()]);
            if ($row->dependencies === null) {
                $row->dependencies = RunStage::query()->where('run_id', $run->id)->where('position', '<', $row->position)->orderBy('position')->get()
                    ->map(fn ($dependency) => ['id' => $dependency->id, 'sha256' => $dependency->result_sha256])->all();
            }
            $bytes = $this->bytes($row);
            if ($processing->persisted_bytes + $bytes - $before > $processing->snapshot['limits']['persisted_bytes']) {
                throw new ScientificFailure('scientific_byte_budget');
            }
            $row->persisted_bytes = $bytes;
            $row->save();
            $processing->persisted_bytes += $bytes - $before;
            if ($error !== null) {
                app(ScientificProcessing::class)->failLocked($run, $processing, $error);

                return;
            }
            $processing->forceFill(['lease_token' => null, 'lease_expires_at' => null, 'generation' => $processing->generation + 1,
                'next_action_at' => $row->stage === 'P4' ? null : now()->addSeconds(300),
                'status' => $row->stage === 'P4' ? 'awaiting_p5_p6' : 'active'])->save();
            if ($row->stage === 'P4') {
                $run->transitionTo(AnalysisRunStatus::Interrupted, 'integration_pending');
                $run->save();
            } else {
                app(ScientificProcessing::class)->dispatch($processing);
            }
        });
    }

    private function bytes(RunStage $row): int
    {
        return strlen($row->request_body ?? '') + strlen($row->response_body ?? '') + strlen($row->result_body ?? '')
            + strlen(json_encode($row->dependencies ?? [], JSON_THROW_ON_ERROR));
    }
}
