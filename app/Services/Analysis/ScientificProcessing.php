<?php

namespace App\Services\Analysis;

use App\Enums\AnalysisRunStatus;
use App\Jobs\AdvanceScientificProcessing;
use App\Models\AnalysisRun;
use App\Models\FileSearchProviderControl;
use App\Models\Project;
use App\Models\RunFileSearch;
use App\Models\RunScientificProcessing;
use App\Models\RunStage;
use App\Models\User;
use App\Services\Claims\SimulatedP6Claims;
use App\Services\Comparison\SimulatedP2Comparison;
use App\Services\Documents\DocumentFiles;
use App\Services\Documents\ProjectFileLock;
use App\Services\Evidence\SimulatedEvidenceRetrieval;
use App\Services\Extraction\SimulatedP1Extraction;
use App\Services\FileSearch\FileSearchCoordinationException;
use App\Services\FileSearch\FileSearchProviderLock;
use App\Services\FileSearch\FileSearchTrial;
use App\Services\FileSearch\LocalPreparationWork;
use App\Services\FileSearch\VerificationCheckpoint;
use App\Services\Selection\SimulatedP3Selection;
use App\Services\Utilization\SimulatedP5Utilization;
use App\Services\Writing\SimulatedP4Writing;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Throwable;

final class ScientificProcessing
{
    /** @template T
     * @param  callable(AnalysisRun,RunFileSearch,RunScientificProcessing|null): T  $operation
     * @return T
     */
    public function locked(int $runId, callable $operation): mixed
    {
        $reference = AnalysisRun::query()->findOrFail($runId);

        return DB::transaction(function () use ($reference, $operation) {
            Project::query()->whereKey($reference->project_id)->lockForUpdate()->firstOrFail();
            $run = AnalysisRun::query()->whereKey($reference->id)->lockForUpdate()->firstOrFail();
            $preparation = RunFileSearch::query()->whereKey($run->id)->lockForUpdate()->firstOrFail();
            FileSearchProviderControl::query()->whereKey($preparation->getAttribute('provider_project_key'))->lockForUpdate()->firstOrFail();
            $processing = RunScientificProcessing::query()->whereKey($run->id)->lockForUpdate()->first();

            return $operation($run, $preparation, $processing);
        });
    }

    /** @param array<string,mixed>|null $profile */
    public function request(User $owner, AnalysisRun $run, string $model, ?array $profile = null): RunScientificProcessing
    {
        ScientificProfile::guard($profile);
        $this->independent();
        $run = $run->fresh();
        Gate::forUser($owner)->authorize('transition', $run);
        LocalPreparationWork::configuration($run);
        $snapshot = $profile ?? ScientificProfile::snapshot($model, $run->runDocuments()->count());
        ScientificProfile::assertCompatible($snapshot);
        if ($snapshot['model'] !== $model || $snapshot['documents'] !== $run->runDocuments()->count()) {
            throw new ScientificFailure('admission_conflict');
        }
        $this->assertProviderQueue($snapshot);
        if (app(FileSearchTrial::class)->integrated() || ($snapshot['authorization_ref'] ?? null) !== null) {
            app(FileSearchTrial::class)->assertScience($snapshot);
            if ($run->id !== app(FileSearchTrial::class)->runId()) {
                throw new ScientificFailure('admission_conflict');
            }
        }
        $snapshot['input_fingerprint'] = $run->input_fingerprint;
        $snapshot['provider_project_key'] = $run->fileSearch?->getAttribute('provider_project_key');
        $fingerprint = ScientificProfile::fingerprint($snapshot);

        // Existing physical locks precede row locks. Original IO is outside transactions.
        return app(FileSearchProviderLock::class)->exclusive((string) $snapshot['provider_project_key'], function () use ($owner, $run, $snapshot, $fingerprint) {
            return app(ProjectFileLock::class)->exclusive($run->project_id, function () use ($owner, $run, $snapshot, $fingerprint) {
                foreach ($run->runDocuments()->get() as $selected) {
                    $original = $selected->document;
                    if ($original === null || $original->project_id !== $run->project_id || $original->sha256 !== $selected->sha256_snapshot
                        || $original->size !== $selected->size_snapshot) {
                        throw new ScientificFailure('original_mismatch');
                    }
                    fclose(app(DocumentFiles::class)->verifiedStream($original));
                }
                if (! RunScientificProcessing::query()->whereKey($run->id)->exists() && $run->fileSearch?->preparation_status->value === 'ready') {
                    app(SimulatedEvidenceRetrieval::class)->assertEligible($owner, $run);
                }

                return $this->locked($run->id, function ($current, $preparation, $existing) use ($owner, $snapshot, $fingerprint) {
                    Gate::forUser($owner)->authorize('transition', $current);
                    if ($existing !== null) {
                        if ($existing->requested_by_user_id !== $owner->id) {
                            throw new ScientificFailure('owner_changed');
                        }
                        if (($existing->snapshot['implementation_version'] ?? null) === 1 && $existing->continuation_snapshot === null) {
                            $this->freezeContinuationLocked($current, $preparation, $existing);
                        }
                        ScientificProfile::assertCompatible(ScientificProfile::forProcessing($existing));
                        if ((($existing->snapshot['version'] ?? 1) !== ($snapshot['version'] ?? 1))
                            || (ScientificProfile::provider($snapshot) && ! hash_equals($existing->fingerprint, $fingerprint))
                            || $existing->snapshot['model'] !== $snapshot['model']
                            || ! hash_equals($existing->fingerprint, ScientificProfile::fingerprint($existing->snapshot))) {
                            throw new ScientificFailure('admission_conflict');
                        }

                        if ($existing->status === 'awaiting_p5_p6') {
                            $this->continueTailLocked($current, $preparation, $existing);
                        }

                        return $existing;
                    }
                    if (! in_array($preparation->preparation_status->value, ['pending', 'preparing', 'indexing', 'ready'], true)
                        || $current->status !== AnalysisRunStatus::Queued || $preparation->cleanup_status->value !== 'not_requested'
                        || $preparation->getAttribute('requested_by_user_id') !== $owner->id || $current->input_fingerprint !== $snapshot['input_fingerprint']) {
                        throw new ScientificFailure('admission_unavailable');
                    }
                    $processing = new RunScientificProcessing;
                    $processing->forceFill(['run_id' => $current->id, 'requested_by_user_id' => $owner->id, 'snapshot' => $snapshot,
                        'fingerprint' => $fingerprint, 'status' => 'waiting', 'generation' => 1, 'next_action_at' => now()->addSeconds(300),
                        'persisted_bytes' => strlen(json_encode($snapshot, JSON_THROW_ON_ERROR))])->save();
                    $position = 0;
                    foreach ($current->runDocuments()->get() as $selected) {
                        foreach (['F2.4', 'P1'] as $phase) {
                            (new RunStage)->forceFill(['run_id' => $current->id, 'run_document_id' => $selected->id, 'stage' => $phase, 'position' => ++$position])->save();
                        }
                    }
                    foreach (['P2', 'P3', 'P4', 'P5', 'P6'] as $phase) {
                        (new RunStage)->forceFill(['run_id' => $current->id, 'stage' => $phase, 'position' => ++$position])->save();
                    }
                    if (! app(FileSearchTrial::class)->integrated() || $preparation->preparation_status->value === 'ready') {
                        $this->dispatch($processing);
                    }

                    return $processing;
                });
            });
        });
    }

    public function dispatch(RunScientificProcessing $processing): void
    {
        $runId = $processing->run_id;
        $generation = $processing->generation;
        $due = ($processing->snapshot['authorization_ref'] ?? null) !== null
            ? app(FileSearchTrial::class)->scientificDue($runId) : null;
        DB::afterCommit(static fn () => Bus::dispatch((new AdvanceScientificProcessing($runId, $generation))
            ->delay($due === null ? null : LocalPreparationWork::queueAvailableAt($due))));
    }

    /** Wake an existing opt-in only. C6 is still purely documentary when no admission exists. */
    public function wake(int $runId): void
    {
        if ((! app()->environment('testing') && ! app(FileSearchTrial::class)->integrated()) || ! RunScientificProcessing::query()->whereKey($runId)->where('status', 'waiting')->exists()) {
            return;
        }
        if (app(FileSearchTrial::class)->integrated() && RunFileSearch::query()->find($runId)?->preparation_status->value !== 'ready') {
            return;
        }
        if (app(FileSearchTrial::class)->integrated()) {
            app(FileSearchTrial::class)->enterScience($runId);
        }
        $this->locked($runId, function ($run, $preparation, $processing): void {
            if ($processing === null || $processing->status !== 'waiting' || $preparation->preparation_status->value !== 'ready') {
                return;
            }
            $processing->forceFill(['generation' => $processing->generation + 1, 'next_action_at' => now()->addSeconds(300)])->save();
            $this->dispatch($processing);
        });
    }

    public function advance(int $runId, int $generation): void
    {
        $this->independent();
        $reference = RunScientificProcessing::query()->find($runId);
        if ($reference === null) {
            return;
        }
        ScientificProfile::guard($reference->snapshot);
        $this->assertProviderQueue($reference->snapshot);
        // This physical lock stays held across HTTP: lease expiry alone never proves process death.
        app(FileSearchProviderLock::class)->exclusive((string) $reference->snapshot['provider_project_key'], function () use ($runId, $generation): void {
            $candidate = AnalysisRun::query()->findOrFail($runId);
            $admission = RunScientificProcessing::query()->findOrFail($runId);
            if ($admission->generation !== $generation || $admission->revoked_at !== null
                || ! in_array($admission->status, ['waiting', 'active', 'interrupted', 'awaiting_p5_p6'], true)) {
                return;
            }
            ScientificProfile::assertCompatible(ScientificProfile::forProcessing($admission));
            if (($admission->snapshot['authorization_ref'] ?? null) !== null) {
                app(FileSearchTrial::class)->assertScience($admission->snapshot, publication: true);
                app(FileSearchTrial::class)->assertScienceTime($admission);
                if (! app(FileSearchTrial::class)->scientificEligible($runId)) {
                    $this->dispatch($admission);

                    return;
                }
            }
            if ($candidate->status === AnalysisRunStatus::Queued && $candidate->fileSearch?->preparation_status->value === 'ready') {
                try {
                    // Complete original IO before the transaction that records the first start.
                    app(SimulatedEvidenceRetrieval::class)->assertEligible($candidate->project->user, $candidate);
                } catch (Throwable) {
                    $this->locked($runId, function ($run, $preparation, $processing) use ($generation): void {
                        if ($processing !== null && $processing->generation === $generation && $run->status === AnalysisRunStatus::Queued) {
                            $this->failLocked($run, $processing, 'scientific_inputs_unavailable');
                        }
                    });

                    return;
                }
            }
            $claim = $this->locked($runId, function ($run, $preparation, $processing) use ($generation) {
                if ($processing === null || $processing->generation !== $generation || $processing->revoked_at !== null
                    || ! in_array($processing->status, ['waiting', 'active', 'interrupted', 'awaiting_p5_p6'], true) || $processing->lease_token !== null) {
                    return null;
                }
                if (! in_array($run->status, [AnalysisRunStatus::Queued, AnalysisRunStatus::Running, AnalysisRunStatus::Interrupted], true)) {
                    return null;
                }
                Gate::forUser($run->project->user)->authorize('transition', $run);
                if ($run->project->user_id !== $processing->requested_by_user_id) {
                    throw new ScientificFailure('owner_changed');
                }
                if ($preparation->preparation_status->value !== 'ready') {
                    return null;
                }
                if ($preparation->cleanup_status->value !== 'not_requested') {
                    throw new ScientificFailure('cleanup_started');
                }
                $this->assertReady($preparation);
                if (! hash_equals($processing->fingerprint, ScientificProfile::fingerprint($processing->snapshot))) {
                    $this->failLocked($run, $processing, 'snapshot_integrity');

                    return null;
                }
                ScientificProfile::assertCompatible(ScientificProfile::forProcessing($processing));
                if ($processing->status === 'awaiting_p5_p6') {
                    $this->continueTailLocked($run, $preparation, $processing, dispatch: false);
                }
                if ($processing->deadline_at?->lte(now())) {
                    $this->failLocked($run, $processing, 'scientific_deadline');

                    return null;
                }
                $stage = $this->nextStage($run->id);
                if ($stage === null || ! in_array($stage->state, ['pending', 'prepared', 'response_recorded'], true)) {
                    return null;
                }
                $processing->forceFill(['status' => 'active', 'lease_token' => (string) Str::uuid(),
                    'lease_expires_at' => now()->addSeconds($processing->snapshot['limits']['lease_seconds']),
                    'deadline_at' => $processing->deadline_at ?? now()->addSeconds($processing->snapshot['limits']['deadline_seconds']),
                    'next_action_at' => now()->addSeconds(300), 'error_code' => null])->save();
                $stage->forceFill(['deliveries' => $stage->deliveries + 1])->save();
                if ($run->status !== AnalysisRunStatus::Running) {
                    $run->transitionTo(AnalysisRunStatus::Running);
                    $run->save();
                }

                return new ScientificContext($run->id, $stage->id, $generation, (string) $processing->lease_token);
            });
            if ($claim === null) {
                return;
            }
            app()->instance(ScientificContext::class, $claim);
            try {
                $run = AnalysisRun::query()->findOrFail($runId);
                $owner = $run->project->user;
                $stage = RunStage::query()->findOrFail($claim->stageId);
                $model = $claim->snapshot()['model'];
                app(SimulatedEvidenceRetrieval::class)->assertEligible($owner, $run);
                $result = match ($stage->stage) {
                    'F2.4' => app(SimulatedEvidenceRetrieval::class)->handle($owner, $run,
                        SimulatedP1Extraction::question($run->runDocuments()->findOrFail($stage->run_document_id)), $model),
                    'P1' => (new SimulatedP1Extraction)->handle($owner, $run, (int) $stage->run_document_id, $model),
                    'P2' => (new SimulatedP2Comparison)->handle($owner, $run, $model),
                    'P3' => (new SimulatedP3Selection)->handle($owner, $run, $model),
                    'P4' => (new SimulatedP4Writing)->handle($owner, $run, $model),
                    'P5' => (new SimulatedP5Utilization)->handle($owner, $run, $model),
                    'P6' => (new SimulatedP6Claims)->handle($owner, $run, $model),
                    default => throw new ScientificFailure('unknown_stage'),
                };
                $claim->complete($result);
            } catch (Throwable $failure) {
                $this->failure($claim, $failure instanceof ScientificFailure ? $failure->reason : 'scientific_processing_error');
                // Safe codes only; provider payloads/exception traces are never put in queue logs.
            } finally {
                app()->forgetInstance(ScientificContext::class);
            }
        });
    }

    public function recover(int $limit = 25): int
    {
        ScientificProfile::guard();
        $this->independent();
        if ($limit < 1 || $limit > 100) {
            throw new ScientificFailure('invalid_recovery_limit');
        }
        $ids = RunScientificProcessing::query()
            ->when(app(FileSearchTrial::class)->integrated(), fn ($q) => $q->whereKey(app(FileSearchTrial::class)->runId()))->whereIn('status', ['waiting', 'active', 'interrupted', 'awaiting_p5_p6'])
            ->where(fn ($q) => $q->whereRaw("snapshot::jsonb->>'implementation_version' = '2'")->orWhereNotNull('continuation_snapshot'))
            ->where(fn ($q) => $q->where('status', 'awaiting_p5_p6')->orWhere('next_action_at', '<=', now()->format('Y-m-d H:i:s.uP'))->orWhere('lease_expires_at', '<=', now()->format('Y-m-d H:i:s.uP')))
            ->orderBy('run_id')->limit($limit)->pluck('run_id');
        $count = 0;
        foreach ($ids as $runId) {
            $row = RunScientificProcessing::query()->whereKey($runId)->firstOrFail();
            ScientificProfile::guard($row->snapshot);
            if (($row->snapshot['authorization_ref'] ?? null) !== null) {
                app(FileSearchTrial::class)->assertScience($row->snapshot, publication: true);
            }
            $this->assertProviderQueue($row->snapshot);
            try {
                $count += (int) app(FileSearchProviderLock::class)->exclusive((string) $row->snapshot['provider_project_key'], function () use ($runId) {
                    return $this->locked($runId, function ($run, $preparation, $processing) {
                        if ($processing === null || $processing->revoked_at !== null || ! in_array($processing->status, ['waiting', 'active', 'interrupted', 'awaiting_p5_p6'], true)
                            || $processing->lease_expires_at?->gt(now())
                            || ($processing->lease_token === null && $processing->next_action_at?->gt(now()))) {
                            return false;
                        }
                        if (! in_array($run->status, [AnalysisRunStatus::Queued, AnalysisRunStatus::Running, AnalysisRunStatus::Interrupted], true)) {
                            return false;
                        }
                        Gate::forUser($run->project->user)->authorize('transition', $run);
                        try {
                            ScientificProfile::assertCompatible(ScientificProfile::forProcessing($processing));
                        } catch (ScientificFailure) {
                            return false;
                        }
                        if ($processing->status === 'awaiting_p5_p6') {
                            $this->continueTailLocked($run, $preparation, $processing, dispatch: false);
                        }
                        $stage = $this->nextStage($run->id);
                        if ($stage?->state === 'sending' && ScientificProfile::provider($processing->snapshot)) {
                            $receipt = app(ScientificReceipt::class)->read($processing, $stage);
                            if ($receipt !== null && $receipt['publication_eligible'] === true && $receipt['generation'] === $processing->generation) {
                                $extra = strlen($receipt['body_base64']);
                                if ($processing->persisted_bytes + $extra > $processing->snapshot['limits']['persisted_bytes']) {
                                    throw new ScientificFailure('scientific_byte_budget');
                                }
                                $stage->forceFill(['state' => 'response_recorded', 'response_body' => $receipt['body_base64'],
                                    'response_sha256' => $receipt['response_sha256'], 'http_status' => $receipt['http_status'],
                                    'persisted_bytes' => $stage->persisted_bytes + $extra])->save();
                                $processing->forceFill(['persisted_bytes' => $processing->persisted_bytes + $extra])->save();
                            }
                        }
                        if ($stage?->state === 'sending') {
                            $stage->forceFill(['state' => 'uncertain', 'error_code' => 'transport_outcome_unknown'])->save();
                            if ($stage->stage === 'P5') {
                                $this->afterUnitLocked($run, $processing, $stage);
                            } else {
                                $this->interruptLocked($run, $processing, 'transport_outcome_unknown');
                            }

                            return $stage->stage === 'P5' && $processing->status === 'active';
                        }
                        if ($stage === null || in_array($stage->state, ['uncertain', 'failed', 'blocked'], true)) {
                            return false;
                        }
                        if ($processing->deadline_at?->lte(now())) {
                            $this->failLocked($run, $processing, 'scientific_deadline');

                            return false;
                        }
                        if ($preparation->cleanup_status->value !== 'not_requested') {
                            $this->failLocked($run, $processing, 'cleanup_started');

                            return false;
                        }
                        $processing->forceFill(['lease_token' => null, 'lease_expires_at' => null, 'generation' => $processing->generation + 1,
                            'next_action_at' => now()->addSeconds(300)])->save();
                        $this->dispatch($processing);

                        return true;
                    });
                });
            } catch (FileSearchCoordinationException) {
                // A live physical owner, including an expired DB lease, cannot be replaced.
            }
        }

        return $count;
    }

    private function failure(ScientificContext $claim, string $code): void
    {
        $this->locked($claim->runId, function ($run, $preparation, $processing) use ($claim, $code): void {
            if ($processing === null || $processing->lease_token !== $claim->token || $processing->generation !== $claim->generation) {
                return;
            }
            $stage = RunStage::query()->whereKey($claim->stageId)->lockForUpdate()->firstOrFail();
            if ($stage->state === 'completed') {
                return;
            }
            if ($stage->state === 'sending') {
                $stage->forceFill(['state' => 'uncertain', 'error_code' => 'transport_outcome_unknown'])->save();
                if ($stage->stage === 'P5') {
                    $this->afterUnitLocked($run, $processing, $stage);
                } else {
                    $this->interruptLocked($run, $processing, 'transport_outcome_unknown');
                }
            } elseif ($stage->state === 'response_recorded' && in_array($code, ['lease_lost', 'scientific_processing_error'], true)) {
                $this->interruptLocked($run, $processing, $code);
            } elseif (in_array($code, ['lease_lost', 'scientific_processing_error'], true)) {
                $this->interruptLocked($run, $processing, $code);
            } else {
                if ($stage->state !== 'failed') {
                    $stage->forceFill(['state' => 'failed', 'error_code' => $code])->save();
                }
                if ($stage->stage === 'P5') {
                    $this->afterUnitLocked($run, $processing, $stage);
                } else {
                    $this->failLocked($run, $processing, $code);
                }
            }
        });
    }

    private function nextStage(int $runId): ?RunStage
    {
        return RunStage::query()->where('run_id', $runId)->where('state', '!=', 'completed')
            ->where(fn ($q) => $q->where('stage', '!=', 'P5')->orWhereNotIn('state', ['failed', 'uncertain']))
            ->orderBy('position')->lockForUpdate()->first();
    }

    private function freezeContinuationLocked(AnalysisRun $run, RunFileSearch $preparation, RunScientificProcessing $processing): void
    {
        if ($processing->status !== 'awaiting_p5_p6' || $processing->lease_token !== null || $processing->revoked_at !== null
            || $run->status !== AnalysisRunStatus::Interrupted || $run->error_code !== 'integration_pending'
            || ! hash_equals($processing->fingerprint, ScientificProfile::fingerprint($processing->snapshot))
            || $processing->snapshot['input_fingerprint'] !== $run->input_fingerprint
            || isset($processing->snapshot['prompts']['P5']) || isset($processing->snapshot['prompts']['P6'])
            || RunStage::query()->where('run_id', $run->id)->whereIn('stage', ['P5', 'P6'])->exists()
            || RunStage::query()->where('run_id', $run->id)->where('state', 'completed')->count() !== 2 * $processing->snapshot['documents'] + 3) {
            throw new ScientificFailure('incompatible_tail_snapshot');
        }
        if ($processing->deadline_at === null || $processing->deadline_at->lte(now())) {
            throw new ScientificFailure('scientific_deadline');
        }
        $this->assertReady($preparation);
        $p4 = app(ScientificResults::class)->get($run->project->user, $run, 'P4');
        if (! $p4['technical_valid']) {
            throw new ScientificFailure('invalid_writing');
        }
        // First-ever tail configuration, explicitly requested by the owner. No original value is replaced.
        $prompts = ScientificProfile::snapshot($processing->snapshot['model'], $processing->snapshot['documents'])['prompts'];
        $tail = ['version' => 1, 'implementation_version' => 2, 'admission_fingerprint' => $processing->fingerprint,
            'model' => $processing->snapshot['model'], 'prompts' => ['P5' => $prompts['P5'], 'P6' => $prompts['P6']]];
        $tail['fingerprint'] = ScientificProfile::fingerprint($tail);
        $bytes = strlen(json_encode($tail, JSON_THROW_ON_ERROR));
        if ($processing->persisted_bytes + $bytes > $processing->snapshot['limits']['persisted_bytes']) {
            throw new ScientificFailure('scientific_byte_budget');
        }
        $processing->forceFill(['continuation_snapshot' => $tail, 'persisted_bytes' => $processing->persisted_bytes + $bytes])->save();
    }

    private function continueTailLocked(AnalysisRun $run, RunFileSearch $preparation, RunScientificProcessing $processing, bool $dispatch = true): void
    {
        ScientificProfile::assertCompatible(ScientificProfile::forProcessing($processing));
        if ($processing->lease_token !== null || $processing->revoked_at !== null
            || $run->status !== AnalysisRunStatus::Interrupted || $run->error_code !== 'integration_pending') {
            throw new ScientificFailure('tail_continuation_unavailable');
        }
        $this->assertReady($preparation);
        $p4 = app(ScientificResults::class)->get($run->project->user, $run, 'P4');
        if (! $p4['technical_valid']) {
            throw new ScientificFailure('invalid_writing');
        }
        foreach (['P5', 'P6'] as $index => $phase) {
            if (! RunStage::query()->where('run_id', $run->id)->where('stage', $phase)->exists()) {
                (new RunStage)->forceFill(['run_id' => $run->id, 'stage' => $phase,
                    'position' => 2 * $processing->snapshot['documents'] + 4 + $index])->save();
            }
        }
        $processing->forceFill(['status' => 'active', 'generation' => $processing->generation + ($dispatch ? 1 : 0),
            'next_action_at' => now()->addSeconds(300)])->save();
        if ($dispatch) {
            $this->dispatch($processing);
        }
    }

    /** Publish the next dispatch or terminal state in the same transaction as the unit result. */
    public function afterUnitLocked(AnalysisRun $run, RunScientificProcessing $processing, RunStage $stage): void
    {
        if (($processing->snapshot['authorization_ref'] ?? null) !== null && $stage->state !== 'completed') {
            if ($stage->state === 'uncertain') {
                $this->interruptLocked($run, $processing, 'transport_outcome_unknown');
            } else {
                $this->failLocked($run, $processing, $stage->error_code ?? 'mandatory_results_incomplete');
            }

            return;
        }
        if ($stage->stage === 'P6') {
            if (RunStage::query()->where('run_id', $run->id)->where('state', '!=', 'completed')->exists()) {
                $this->failLocked($run, $processing, 'mandatory_results_incomplete');

                return;
            }
            $run->transitionTo(AnalysisRunStatus::Completed);
            $run->save(); // Model verifies the fenced context and all retained mandatory results.
            $processing->forceFill(['status' => 'completed', 'error_code' => null, 'lease_token' => null,
                'lease_expires_at' => null, 'generation' => $processing->generation + 1, 'next_action_at' => null])->save();

            return;
        }
        $processing->forceFill(['lease_token' => null, 'lease_expires_at' => null, 'generation' => $processing->generation + 1,
            'next_action_at' => now()->addSeconds(300), 'status' => 'active',
            'error_code' => $stage->stage === 'P5' ? $stage->error_code : null])->save();
        $this->dispatch($processing);
    }

    public function interruptLocked(AnalysisRun $run, RunScientificProcessing $processing, string $code): void
    {
        if ($run->status === AnalysisRunStatus::Running) {
            $run->transitionTo(AnalysisRunStatus::Interrupted, $code);
            $run->save();
        }
        $processing->forceFill(['status' => 'interrupted', 'error_code' => $code, 'lease_token' => null, 'lease_expires_at' => null,
            'next_action_at' => $code === 'transport_outcome_unknown' ? null : now()->addSeconds(300)])->save();
    }

    public function failLocked(AnalysisRun $run, RunScientificProcessing $processing, string $code): void
    {
        if (in_array($run->status, [AnalysisRunStatus::Queued, AnalysisRunStatus::Running, AnalysisRunStatus::Interrupted], true)) {
            $run->transitionTo(AnalysisRunStatus::Failed, $code);
            $run->save();
        }
        $processing->forceFill(['status' => 'failed', 'error_code' => $code, 'lease_token' => null, 'lease_expires_at' => null, 'next_action_at' => null])->save();
    }

    /** Called under project/run/preparation locks by cancellation and revocation. */
    public function stopLocked(AnalysisRun $run, bool $revoked): void
    {
        $processing = RunScientificProcessing::query()->whereKey($run->id)->lockForUpdate()->first();
        if ($processing === null) {
            return;
        }
        foreach (RunStage::query()->where('run_id', $run->id)->whereIn('state', ['pending', 'prepared', 'sending'])->lockForUpdate()->get() as $stage) {
            $stage->forceFill(['state' => $stage->state === 'sending' ? 'uncertain' : 'blocked',
                'error_code' => $stage->state === 'sending' ? 'transport_outcome_unknown' : ($revoked ? 'revoked' : 'cancelled')])->save();
        }
        $processing->forceFill(['status' => ($revoked || $processing->revoked_at !== null) ? 'revoked' : 'cancelled', 'revoked_at' => $processing->revoked_at ?? ($revoked ? now() : null),
            'generation' => $processing->generation + 1, 'next_action_at' => null])->save();
        // Keep the lease: fencing is not proof that the process has terminated.
    }

    /** Recheck mutable documentary guards under the already-held row locks; no file IO. */
    public function assertReady(RunFileSearch $preparation): void
    {
        if ($preparation->preparation_status->value !== 'ready' || $preparation->cleanup_status->value !== 'not_requested'
            || $preparation->getAttribute('lease_token') !== null || $preparation->getAttribute('error_code') !== null
            || $preparation->providerControl?->getAttribute('pause_code') !== null || $preparation->providerControl?->getAttribute('busy_token') !== null
            || $preparation->documents()->where('status', '!=', 'active')->exists()
            || $preparation->documents()->whereNotNull('error_code')->exists()
            || $preparation->operations()->where('state', 'prepared')->whereDoesntHave('observations', fn ($query) => $query->whereIn('state', ['confirmed', 'rejected']))->exists()) {
            throw new ScientificFailure('documentary_state_changed');
        }
        VerificationCheckpoint::assertEvidence($preparation, complete: true);
    }

    /** @param array<string,mixed> $snapshot */
    private function assertProviderQueue(array $snapshot): void
    {
        $connection = ($snapshot['authorization_ref'] ?? null) !== null ? 'scientific_trial' : 'database';
        $retry = (int) config('queue.connections.'.$connection.'.retry_after');
        if ($retry <= $snapshot['limits']['lease_seconds']
            || (ScientificProfile::provider($snapshot) && $retry < $snapshot['limits']['retry_after_seconds'])) {
            throw new ScientificFailure('unsafe_queue_timing');
        }
    }

    public function independent(): void
    {
        if (DB::transactionLevel() !== 0) {
            throw new ScientificFailure('independent_transaction_required');
        }
    }
}
