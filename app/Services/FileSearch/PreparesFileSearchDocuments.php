<?php

namespace App\Services\FileSearch;

use App\Actions\RequestFileSearchPreparation;
use App\Enums\FileSearchOperationState;
use App\Models\AnalysisRun;
use App\Models\FileSearchOperation;
use App\Models\FileSearchProviderControl;
use App\Models\RunFileSearch;
use App\Models\RunFileSearchDocument;
use App\Services\Analysis\AnalysisConfiguration;
use App\Services\Documents\DocumentFiles;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Throwable;

/** Document extension of the existing admission coordinator; no additional transport. */
trait PreparesFileSearchDocuments
{
    /** Explicit C4 activation, or bounded manual recovery. Dispatch happens outside the lock. */
    public function scheduleDocuments(int $runId, bool $recover = false): bool
    {
        FileSearchTrial::entry($runId);
        FileSearchSimulation::assertDocumentsEnabled();
        if (FileSearchSimulation::inventoryRequested() && $this->inventoryCandidate($runId)) {
            return $this->scheduleInventory($runId, $recover);
        }
        $preparation = RunFileSearch::query()->find($runId);
        if ($preparation === null || $preparation->remote_store_name === null) {
            return false;
        }
        try {
            app(RequestFileSearchPreparation::class)->handle($preparation->run->project->user, $preparation->run);
            $scheduled = $this->locks->exclusive($preparation->getAttribute('provider_project_key'), function ($lease) use ($preparation, $recover): bool {
                return $this->transaction(function () use ($preparation, $recover, $lease): bool {
                    [, $current, $control, $now] = $this->documentContext($preparation->run_id, $lease);
                    $this->recoverDocumentPermit($current, $control, $now);
                    if ($current->preparation_status->value === 'needs_review' || $current->getAttribute('lease_token') !== null
                        || $control->getAttribute('busy_token') !== null || ! $this->documentProfile($current)) {
                        return false;
                    }
                    if ($control->getAttribute('pause_code') !== null
                        && ! ($control->getAttribute('pause_code') === 'provider_quota' && $control->getAttribute('paused_until')?->lte($now))) {
                        return false;
                    }
                    $selected = $this->nextDocument($current);
                    $next = $current->getAttribute('next_action_at');
                    if ($selected === null || ($next === null && ! $this->initialDocumentHandoff($current, $now))
                        || ($recover && $next?->gt($now))) {
                        return false;
                    }
                    if (! $recover && ($current->operations()->whereNotNull('run_document_id')->exists() || $current->getAttribute('next_action_at') !== null)) {
                        return false;
                    }
                    $current->forceFill(['next_action_at' => $this->documentContinuationAt($current, $control, $now->addSeconds(10)), 'updated_at' => $now])->save();

                    return true;
                });
            });
            if ($scheduled) {
                $this->dispatchDocumentContinuation($runId);
            }

            return $scheduled;
        } catch (Throwable) {
            return false;
        }
    }

    /** Only the interrupted, confirmed C3 -> C4 handoff may acquire its first due date. */
    private function initialDocumentHandoff(RunFileSearch $preparation, CarbonImmutable $now): bool
    {
        return $preparation->preparation_status->value === 'preparing'
            && $preparation->remote_store_name !== null
            && $preparation->getAttribute('next_action_at') === null
            && $preparation->getAttribute('lease_token') === null
            && $preparation->getAttribute('requested_at')->addSeconds($preparation->execution_policy_snapshot['preparation_window_seconds'])->gt($now)
            && ! $preparation->documents()->where('status', '!=', 'pending')->exists()
            && ! $preparation->operations()->whereNotNull('run_document_id')->exists();
    }

    /** One pair of upload POSTs, or one follow-up GET. */
    public function advanceDocument(int $runId): bool
    {
        FileSearchTrial::entry($runId);
        FileSearchSimulation::assertDocumentsEnabled();
        if (FileSearchSimulation::inventoryRequested() && $this->inventoryCandidate($runId)) {
            return $this->advanceInventory($runId);
        }
        $started = app(FileSearchDocumentClock::class)->seconds();
        $preparation = RunFileSearch::query()->find($runId);
        if ($preparation === null || $preparation->remote_store_name === null || $preparation->getAttribute('next_action_at') === null
            || ! in_array($preparation->preparation_status->value, ['preparing', 'indexing'], true)) {
            return false;
        }
        $stream = null;
        $previousNext = $preparation->getRawOriginal('next_action_at');
        try {
            // F1 lock and complete original verification finish before the provider lock/SQL.
            app(RequestFileSearchPreparation::class)->handle($preparation->run->project->user, $preparation->run);
            $selected = $this->nextDocument($preparation);
            if ($selected === null) {
                return false;
            }
            $stream = app(DocumentFiles::class)->verifiedStream($selected->runDocument->document);
            $advanced = $this->locks->exclusive($preparation->getAttribute('provider_project_key'), function ($lease) use ($runId, $selected, $stream, $started): bool {
                $claim = $this->claimDocument($runId, $selected->run_document_id, $lease, $started);
                if ($claim === null) {
                    return false;
                }
                $current = RunFileSearch::query()->findOrFail($runId);
                $profile = AnalysisConfiguration::validate($current->run->configuration_snapshot)['indexing_profile'];
                $gateway = new FileSearchGateway($profile, $runId);
                $received = null;
                try {
                    $intent = FileSearchOperation::query()->findOrFail($claim->intentId);
                    if ($intent->kind->value === 'start_upload') {
                        $this->dispatchDocumentBarrier($claim, $lease, $started, FileSearchTrial::requested() ? 65 : 45);
                        $session = $gateway->startUpload($current->remote_store_name, $selected->runDocument->size_snapshot, 'soa-'.$selected->correlation_key);
                        $claim = $this->beginDocumentFinish($claim, $lease);
                        $this->dispatchDocumentBarrier($claim, $lease, $started, 20, wait: true);
                        $received = $gateway->finishUpload($session, $stream);
                    } else {
                        $this->dispatchDocumentBarrier($claim, $lease, $started, 20);
                        $document = $selected->fresh();
                        $received = $intent->kind->value === 'get_operation'
                            ? $gateway->getOperation($current->remote_store_name, $document->getAttribute('remote_operation_name'))
                            : $gateway->getDocument($current->remote_store_name, $document->getAttribute('remote_document_name'));
                    }
                    if (app(FileSearchDocumentClock::class)->seconds() - $started >= FileSearchTrial::logicalSeconds()) {
                        throw new FileSearchCoordinationException('document_job_deadline');
                    }
                    $this->resolveDocument($claim, $lease, $received);

                    return true;
                } catch (Throwable $exception) {
                    GatewayDiagnostic::record($runId, $received === null ? 'advance_document' : 'resolve_document',
                        $received === null ? 'gateway_or_dispatch' : 'resolution_or_persistence', $exception);
                    // Resolve an ambiguous local commit by rereading; never replay a POST.
                    $root = FileSearchOperation::query()->find($claim->intentId);
                    if ($root?->observations()->whereIn('state', ['confirmed', 'rejected', 'awaiting_remote'])->exists()
                        && RunFileSearch::query()->find($runId)?->getAttribute('lease_token') === null) {
                        return true;
                    }
                    try {
                        $this->failDocumentWork($claim, $lease, $exception instanceof FileSearchException ? $exception : null, $received);
                    } catch (Throwable $persistenceFailure) {
                        GatewayDiagnostic::record($runId, 'fail_document_work', 'failure_persistence', $persistenceFailure);
                        // Durable barrier and occupied permit remain the no-resend protection.
                    }

                    return false;
                }
            });
            // Also handles a lost GET result. Never dispatch while holding the physical lock.
            if ($advanced || RunFileSearch::query()->findOrFail($runId)->getRawOriginal('next_action_at') !== $previousNext) {
                $this->dispatchDocumentContinuation($runId);
            }

            return $advanced;
        } catch (Throwable) {
            throw new FileSearchCoordinationException('document_preparation_blocked');
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    private function dispatchDocumentContinuation(int $runId): void
    {
        $next = RunFileSearch::query()->find($runId)?->getAttribute('next_action_at');
        if ($next !== null) {
            LocalPreparationWork::dispatch($runId, $next);
        }
    }

    private function documentContinuationAt(RunFileSearch $preparation, FileSearchProviderControl $control, ?CarbonImmutable $next): ?CarbonImmutable
    {
        if ($next === null) {
            return null;
        }
        if (FileSearchTrial::requested()) {
            $next = $next->max($control->getAttribute('next_request_at') ?? $next);
            if (app(FileSearchTrial::class)->continuationAt($preparation->run_id, LocalPreparationWork::queueAvailableAt($next)) === null) {
                return null;
            }
        }
        $deadline = $preparation->getAttribute('requested_at')->addSeconds($preparation->execution_policy_snapshot['preparation_window_seconds']);
        $document = $this->nextDocument($preparation);
        if ($document !== null) {
            $deadline = $deadline->min($this->documentDeadline($preparation, $document));
        }
        if (LocalPreparationWork::queueAvailableAt($next)->gte($deadline)) {
            if ($document !== null) {
                $this->stopDocument($preparation, $document, app(FileSearchDocumentClock::class)->now(), 'document_window_exhausted');
            } else {
                $this->stopInventory($preparation, app(FileSearchDocumentClock::class)->now(), 'verification_time_insufficient');
            }

            return null;
        }

        // Keep internal microseconds. Only the queue boundary is rounded, within existing windows.
        return $next;
    }

    /** A moved provider date replaces a due delivery once; early duplicates leave it intact. */
    private function deferTrialContinuation(RunFileSearch $preparation, FileSearchProviderControl $control, CarbonImmutable $now): void
    {
        if (FileSearchTrial::requested()) {
            $preparation->forceFill(['next_action_at' => $this->documentContinuationAt($preparation, $control, $control->getAttribute('next_request_at')),
                'updated_at' => $now])->save();
        }
    }

    /** @return array{AnalysisRun, RunFileSearch, FileSearchProviderControl, CarbonImmutable, array<string, int|null>} */
    private function documentContext(int $runId, FileSearchProviderLease $lease): array
    {
        FileSearchSimulation::assertDocumentsEnabled();
        $reference = RunFileSearch::query()->findOrFail($runId);

        return $this->locked($reference->run->project->user, $runId, $lease, admission: false, recovery: true, documents: true);
    }

    private function nextDocument(RunFileSearch $preparation): ?RunFileSearchDocument
    {
        foreach ($preparation->run->runDocuments()->with('fileSearch')->get() as $selected) {
            if ($selected->fileSearch === null || $selected->fileSearch->status->value !== 'active') {
                return $selected->fileSearch;
            }
        }

        return null;
    }

    private function documentProfile(RunFileSearch $preparation): bool
    {
        $configuration = AnalysisConfiguration::validate($preparation->run->configuration_snapshot);
        $limits = $configuration['indexing_profile']['limits'];
        $policy = OperationalPolicy::validate($preparation->execution_policy_snapshot);
        if (FileSearchTrial::requested()) {
            app(FileSearchTrial::class)->identity($preparation->run_id);

            return $configuration === FileSearchTrial::configuration() && $policy === FileSearchTrial::policy();
        }

        return $limits['connect_timeout_seconds'] === 5 && $limits['request_timeout_seconds'] === 15
            && $policy['min_request_interval_seconds'] === 1 && $policy['max_polls_per_document'] === 12
            && $policy['document_window_seconds'] === 300
            && ($policy['preparation_window_seconds'] === 1800
                || (FileSearchSimulation::inventoryRequested() && $policy === OperationalPolicy::inventorySimulation()
                    && ($preparation->run->runDocuments()->count() === 5
                        || (app()->environment('testing') && config('file_search.simulate_scientific_preparation') === true
                            && $preparation->run->runDocuments()->count() >= 5 && $preparation->run->runDocuments()->count() <= 50))));
    }

    private function claimDocument(int $runId, int $documentId, FileSearchProviderLease $lease, float $started): ?FileSearchClaim
    {
        return $this->transaction(function () use ($runId, $documentId, $lease, $started): ?FileSearchClaim {
            [, $preparation, $control, $now, $policy] = $this->documentContext($runId, $lease);
            $this->recoverDocumentPermit($preparation, $control, $now);
            if ($preparation->preparation_status->value === 'needs_review' || $control->getAttribute('busy_token') !== null
                || $preparation->getAttribute('lease_token') !== null || $preparation->getAttribute('next_action_at') === null
                || $preparation->getAttribute('next_action_at')->gt($now)) {
                return null;
            }
            $document = $this->nextDocument($preparation);
            if ($document === null || $document->run_document_id !== $documentId) {
                return null;
            }
            if (! $this->documentProfile($preparation)) {
                $this->stopDocument($preparation, $document, $now, 'document_budget_incompatible');

                return null;
            }
            if ($control->getAttribute('pause_code') === 'provider_quota' && $control->getAttribute('paused_until')?->lte($now)) {
                $control->forceFill(['pause_code' => null, 'paused_until' => null, 'updated_at' => $now])->save();
            }
            if ($control->getAttribute('pause_code') !== null) {
                return null;
            }
            if ($control->getAttribute('next_request_at')?->gt($now)) {
                $this->deferTrialContinuation($preparation, $control, $now);

                return null;
            }
            if ($this->documentDeadline($preparation, $document)->lte($now)) {
                $this->stopDocument($preparation, $document, $now, 'document_window_exhausted');

                return null;
            }
            $upload = $document->status->value === 'pending';
            if (! $upload && $document->status->value !== 'indexing') {
                $this->stopDocument($preparation, $document, $now, 'document_session_lost');

                return null;
            }
            if (! $upload && $this->documentReadCount($document) >= 12) {
                $this->stopDocument($preparation, $document, $now, 'document_polls_exhausted');

                return null;
            }
            $expires = $now->addSeconds(FileSearchTrial::leaseSeconds())->min($preparation->getAttribute('requested_at')->addSeconds($policy['preparation_window_seconds']));
            if (FileSearchTrial::logicalSeconds() - (app(FileSearchDocumentClock::class)->seconds() - $started) < ($upload ? (FileSearchTrial::requested() ? 65 : 45) : 20)
                || $now->diffInSeconds($expires, false) < ($upload ? (FileSearchTrial::requested() ? 65 : 45) : 20)) {
                $this->stopDocument($preparation, $document, $now, 'document_time_insufficient');

                return null;
            }
            $finished = $document->operations()->where('kind', 'finish_upload')->where('state', 'confirmed')
                ->where('remote_resource_name', $document->getAttribute('remote_operation_name'))->exists();
            $kind = $upload ? 'start_upload' : ($finished ? 'get_document' : 'get_operation');
            $existing = $document->operations()->whereNull('intent_id')->where('kind', $kind)
                ->whereDoesntHave('observations')->first();
            if ($upload && $document->operations()->whereNull('intent_id')->whereIn('kind', ['start_upload', 'finish_upload'])->whereHas('observations')->exists()) {
                $this->stopDocument($preparation, $document, $now, 'document_outcome_unknown');

                return null;
            }
            $missingFinish = $upload && ! $document->operations()->whereNull('intent_id')->where('kind', 'finish_upload')->exists();
            $this->capacity($control, $runId, $now, $policy, (int) ($existing === null) + (int) $missingFinish);
            $intent = $existing ?? $this->documentIntent($preparation, $document, $kind, $now);
            if ($missingFinish) {
                $this->documentIntent($preparation, $document, 'finish_upload', $now);
            }
            $token = (string) Str::uuid();
            $preparation->forceFill(['lease_token' => $token, 'lease_expires_at' => $expires, 'updated_at' => $now])->save();
            $control->forceFill(['busy_run_id' => $runId, 'busy_intent_id' => $intent->id, 'busy_token' => $token, 'busy_since' => $now, 'updated_at' => $now])->save();

            return new FileSearchClaim($runId, $intent->id, $token);
        });
    }

    private function documentIntent(RunFileSearch $preparation, RunFileSearchDocument $document, string $kind, CarbonImmutable $now): FileSearchOperation
    {
        $intent = new FileSearchOperation;
        $selected = $document->runDocument;
        $intent->forceFill([
            'run_id' => $preparation->run_id, 'run_document_id' => $document->run_document_id,
            'event_key' => (string) Str::uuid(), 'subject_key' => 'document:'.$document->run_document_id,
            'kind' => $kind, 'state' => 'prepared', 'remote_store_name' => $preparation->remote_store_name,
            'remote_resource_name' => $kind === 'get_operation'
                ? $document->getAttribute('remote_operation_name')
                : ($document->getAttribute('remote_document_name') ?? $document->getAttribute('remote_operation_name')),
            'request_fingerprint' => hash('sha256', json_encode([$kind, $preparation->run_id, $preparation->remote_store_name,
                $selected->id, $selected->sha256_snapshot, $selected->size_snapshot, $preparation->run->configuration_snapshot], JSON_THROW_ON_ERROR)),
            'created_at' => $now,
        ])->save();

        return $intent;
    }

    /** @return array{RunFileSearch, FileSearchProviderControl, FileSearchOperation, RunFileSearchDocument, CarbonImmutable} */
    private function ownedDocument(FileSearchClaim $claim, FileSearchProviderLease $lease, bool $fresh = true): array
    {
        [, $preparation, $control, $now] = $this->documentContext($claim->runId, $lease);
        $intent = FileSearchOperation::query()->whereKey($claim->intentId)->lockForUpdate()->firstOrFail();
        if (! $claim->owns($preparation, $control) || ($fresh && $preparation->getAttribute('lease_expires_at')->lte($now))
            || $intent->run_id !== $claim->runId || $intent->intent_id !== null || $intent->run_document_id === null
            || ! in_array($intent->kind->value, ['start_upload', 'finish_upload', 'get_operation', 'get_document'], true)) {
            throw new FileSearchCoordinationException('stale_claim');
        }
        $document = RunFileSearchDocument::query()->whereKey($intent->run_document_id)->lockForUpdate()->firstOrFail();

        return [$preparation, $control, $intent, $document, $now];
    }

    private function dispatchDocumentBarrier(FileSearchClaim $claim, FileSearchProviderLease $lease, float $started, int $required, bool $wait = false): void
    {
        if ($wait) {
            $next = RunFileSearch::query()->findOrFail($claim->runId)->providerControl->getAttribute('next_request_at');
            $delay = $this->clock()->diffInSeconds($next, false);
            if ($delay > (FileSearchTrial::requested() ? 20 : 1)) {
                throw new FileSearchCoordinationException('document_rate_limited');
            }
            app(FileSearchDocumentClock::class)->wait(max(0, $delay));
        }
        FileSearchTrial::entry($claim->runId);
        $this->transaction(function () use ($claim, $lease, $started, $required): void {
            [$preparation, $control, $intent, $document, $now] = $this->ownedDocument($claim, $lease);
            if ($intent->observations()->exists() || $control->getAttribute('pause_code') !== null || $control->getAttribute('next_request_at')?->gt($now)) {
                throw new FileSearchCoordinationException('document_dispatch_blocked');
            }
            $this->documentBudget($preparation, $document, $now, $started, $required);
            $this->documentObserve($intent, 'dispatched', $now);
            if ($intent->kind->value === 'start_upload') {
                $document->forceFill(['status' => 'uploading', 'remote_store_name' => $preparation->remote_store_name, 'updated_at' => $now])->save();
            }
            $control->forceFill(['next_request_at' => $now->addSecond(), 'updated_at' => $now])->save();
            $this->ownedDocument($claim, $lease);
        });
        // A committed barrier can become stale; never send after a failed post-commit check.
        $this->transaction(function () use ($claim, $lease, $started, $required): void {
            [$preparation, $control, , $document, $now] = $this->ownedDocument($claim, $lease);
            if ($control->getAttribute('pause_code') !== null) {
                throw new FileSearchCoordinationException('provider_paused');
            }
            $this->documentBudget($preparation, $document, $now, $started, $required);
            FileSearchSimulation::assertDocumentsEnabled();
        });
    }

    private function documentBudget(RunFileSearch $preparation, RunFileSearchDocument $document, CarbonImmutable $now, float $started, int $required): void
    {
        $deadline = $preparation->getAttribute('lease_expires_at')->min($this->documentDeadline($preparation, $document));
        if (FileSearchTrial::logicalSeconds() - (app(FileSearchDocumentClock::class)->seconds() - $started) < $required || $now->diffInSeconds($deadline, false) < $required) {
            throw new FileSearchCoordinationException('document_time_insufficient');
        }
    }

    private function beginDocumentFinish(FileSearchClaim $claim, FileSearchProviderLease $lease): FileSearchClaim
    {
        return $this->transaction(function () use ($claim, $lease): FileSearchClaim {
            [, $control, $intent, $document, $now] = $this->ownedDocument($claim, $lease);
            $this->documentObserve($intent, 'confirmed', $now);
            $finish = $document->operations()->whereNull('intent_id')->where('kind', 'finish_upload')->whereDoesntHave('observations')->firstOrFail();
            $control->forceFill(['busy_intent_id' => $finish->id, 'updated_at' => $now])->save();
            $preparation = RunFileSearch::query()->findOrFail($claim->runId);

            return new FileSearchClaim($claim->runId, $finish->id, $preparation->getAttribute('lease_token'));
        });
    }

    private function resolveDocument(FileSearchClaim $claim, FileSearchProviderLease $lease, RemoteOperation|RemoteDocument $result): void
    {
        $this->transaction(function () use ($claim, $lease, $result): void {
            [$preparation, $control, $intent, $document, $now] = $this->ownedDocument($claim, $lease);
            if ($this->documentDeadline($preparation, $document)->lte($now)) {
                throw new FileSearchCoordinationException('document_window_exhausted');
            }
            if ($intent->observations()->orderByDesc('id')->first()?->state !== FileSearchOperationState::Dispatched) {
                throw new FileSearchCoordinationException('document_result_conflict');
            }
            if ($result instanceof RemoteOperation) {
                if ($document->getAttribute('remote_operation_name') !== null && $document->getAttribute('remote_operation_name') !== $result->name) {
                    throw new FileSearchCoordinationException('document_identity_conflict');
                }
                if ($result->documentName !== null) {
                    if ($document->getAttribute('remote_document_name') !== null && $document->getAttribute('remote_document_name') !== $result->documentName) {
                        throw new FileSearchCoordinationException('document_identity_conflict');
                    }
                    // Preserve provisional identity when later pending replies omit it.
                    $document->forceFill(['remote_document_name' => $result->documentName]);
                }
                $document->forceFill(['remote_operation_name' => $result->name, 'status' => 'indexing', 'updated_at' => $now])->save();
                $preparation->forceFill(['preparation_status' => 'indexing', 'updated_at' => $now])->save();
                $finish = $intent->kind->value === 'finish_upload' ? $intent : $document->operations()->whereNull('intent_id')->where('kind', 'finish_upload')->firstOrFail();
                if ($intent->kind->value !== 'finish_upload') {
                    $this->documentObserve($intent, 'confirmed', $now, resource: $result->name);
                }
                if ($result->done) {
                    $this->documentObserve($finish, $result->errorCode === null ? 'confirmed' : 'rejected', $now,
                        $result->errorCode === null ? null : 'document_operation_failed', $result->name);
                    if ($result->errorCode !== null) {
                        $this->stopDocument($preparation, $document, $now, 'document_operation_failed');
                    }
                } elseif ($intent->kind->value === 'finish_upload') {
                    $this->documentObserve($finish, 'awaiting_remote', $now, resource: $result->name);
                }
            } else {
                if ($document->getAttribute('remote_document_name') !== $result->name) {
                    throw new FileSearchCoordinationException('document_identity_conflict');
                }
                $this->documentObserve($intent, 'confirmed', $now, resource: $result->name);
                $document->forceFill(['provider_state' => $result->providerState, 'updated_at' => $now]);
                if ($result->providerState === 'STATE_ACTIVE') {
                    $document->forceFill(['status' => 'active', 'active_at' => $now]);
                }
                $document->save();
                if ($result->providerState === 'STATE_FAILED') {
                    $this->stopDocument($preparation, $document, $now, 'document_provider_failed');
                }
            }
            $this->completeDocumentPermit($claim, $lease, $preparation, $control, $document, $now);
        });
    }

    private function completeDocumentPermit(FileSearchClaim $claim, FileSearchProviderLease $lease, RunFileSearch $preparation, FileSearchProviderControl $control, RunFileSearchDocument $document, CarbonImmutable $now): void
    {
        $this->ownedDocument($claim, $lease);
        $next = null;
        if ($preparation->preparation_status->value !== 'needs_review' && $this->nextDocument($preparation) !== null) {
            $next = $now->addSeconds($document->status->value === 'active' ? 1 : 10);
            if ($control->getAttribute('paused_until') !== null) {
                $next = $next->max($control->getAttribute('paused_until'));
            }
        }
        if ($preparation->preparation_status->value === 'indexing' && $this->nextDocument($preparation) === null
            && FileSearchSimulation::inventoryRequested()) {
            $this->initializeInventory($preparation, $control, $now);
            $next = $preparation->getAttribute('next_action_at');
        }
        $expires = $preparation->getAttribute('lease_expires_at');
        $this->clearPermit($preparation, $control, $now, $next);
        $this->locks->assertHeld($preparation->getAttribute('provider_project_key'), $lease);
        if ($expires->lte($this->clock())) {
            throw new FileSearchCoordinationException('stale_claim');
        }
    }

    private function failDocumentWork(FileSearchClaim $claim, FileSearchProviderLease $lease, ?FileSearchException $failure, RemoteOperation|RemoteDocument|null $received): void
    {
        $this->transaction(function () use ($claim, $lease, $failure, $received): void {
            [$preparation, $control, $intent, $document, $now] = $this->ownedDocument($claim, $lease, fresh: false);
            $last = $intent->observations()->orderByDesc('id')->first();
            $read = in_array($intent->kind->value, ['get_operation', 'get_document'], true);
            if ($read) {
                if ($last?->state === FileSearchOperationState::Dispatched) {
                    $this->documentObserve($intent, 'rejected', $now, 'document_read_failed', http: $failure?->httpStatus);
                } elseif ($last === null) {
                    $this->documentObserve($intent, 'rejected', $now, 'document_read_not_sent');
                } else {
                    throw new FileSearchCoordinationException('document_result_conflict');
                }
                if ($failure !== null) {
                    $this->pause($control, $now, $failure);
                }
                if ($failure === null || $failure->failure === FileSearchFailure::MalformedResponse || $failure->failure === FileSearchFailure::Authentication
                    || ($failure->httpStatus === 404 && $intent->kind->value === 'get_operation')) {
                    $this->stopDocument($preparation, $document, $now, 'document_read_requires_review');
                }
            } else {
                if ($last?->state === FileSearchOperationState::Dispatched) {
                    $uncertain = $received !== null || $failure === null || $failure->outcomeUncertain;
                    $this->documentObserve($intent, $uncertain ? 'uncertain' : 'rejected', $now, 'document_outcome_unknown', $received?->name, $failure?->httpStatus);
                    $this->pause($control, $now, $uncertain ? new FileSearchException(FileSearchFailure::Transport, outcomeUncertain: true) : $failure);
                } elseif ($last === null) {
                    $this->documentObserve($intent, 'rejected', $now, 'document_not_sent');
                } else {
                    throw new FileSearchCoordinationException('document_result_conflict');
                }
                $this->stopDocument($preparation, $document, $now, 'document_session_or_result_lost');
            }
            // An expired matching owner can only block/preserve evidence, never confirm a result.
            if ($preparation->getAttribute('lease_expires_at')->lte($now)) {
                $this->clearPermit($preparation, $control, $now, $read && $preparation->preparation_status->value !== 'needs_review' ? $now->addSeconds(10) : null);
            } else {
                $this->completeDocumentPermit($claim, $lease, $preparation, $control, $document, $now);
            }
        });
    }

    private function recoverDocumentPermit(RunFileSearch $preparation, FileSearchProviderControl $control, CarbonImmutable $now): void
    {
        if ($preparation->getAttribute('lease_token') === null) {
            // A revoked worker cannot write using its old token. A subsequent owner
            // of the physical lock may conservatively classify the durable barrier.
            if ($control->getAttribute('busy_token') === null) {
                $roots = $preparation->operations()->whereNull('intent_id')->whereIn('kind', ['start_upload', 'finish_upload', 'get_operation', 'get_document'])->lockForUpdate()->get();
                foreach ($roots as $root) {
                    $last = $root->observations()->latest('id')->first();
                    if (in_array($root->kind->value, ['get_operation', 'get_document'], true)) {
                        if ($last?->state === FileSearchOperationState::Dispatched) {
                            $this->documentObserve($root, 'rejected', $now, 'document_read_result_lost');
                            $preparation->forceFill(['next_action_at' => $this->documentContinuationAt($preparation, $control, $now->addSeconds(10)), 'updated_at' => $now])->save();
                        }

                        continue;
                    }
                    if (in_array($last?->state, [FileSearchOperationState::Dispatched, FileSearchOperationState::Uncertain], true)) {
                        if ($last->state === FileSearchOperationState::Dispatched) {
                            $this->documentObserve($root, 'uncertain', $now, 'document_outcome_unknown');
                        }
                        $document = RunFileSearchDocument::query()->whereKey($root->run_document_id)->lockForUpdate()->firstOrFail();
                        $this->stopDocument($preparation, $document, $now, 'document_session_or_result_lost');
                        $control->forceFill(['pause_code' => 'document_uncertain', 'paused_until' => null, 'updated_at' => $now])->save();

                        return;
                    }
                }
            }

            return;
        }
        if ($preparation->getAttribute('lease_expires_at')->gt($now) || $control->getAttribute('busy_run_id') !== $preparation->run_id
            || $control->getAttribute('busy_token') !== $preparation->getAttribute('lease_token')) {
            return;
        }
        $intent = FileSearchOperation::query()->whereKey($control->getAttribute('busy_intent_id'))->lockForUpdate()->firstOrFail();
        if ($intent->run_id !== $preparation->run_id || $intent->intent_id !== null || $intent->run_document_id === null) {
            throw new FileSearchCoordinationException('document_recovery_conflict');
        }
        $document = RunFileSearchDocument::query()->whereKey($intent->run_document_id)->lockForUpdate()->firstOrFail();
        $last = $intent->observations()->orderByDesc('id')->first();
        $read = in_array($intent->kind->value, ['get_operation', 'get_document'], true);
        if ($last?->state === FileSearchOperationState::Dispatched) {
            $this->documentObserve($intent, $read ? 'rejected' : 'uncertain', $now, $read ? 'document_read_result_lost' : 'document_outcome_unknown');
        } elseif ($last !== null) {
            throw new FileSearchCoordinationException('document_recovery_conflict');
        }
        if (! $read && ($last !== null || $document->status->value === 'uploading')) {
            $this->stopDocument($preparation, $document, $now, 'document_session_or_result_lost');
            $control->forceFill(['pause_code' => 'document_uncertain', 'paused_until' => null, 'updated_at' => $now])->save();
        }
        $this->clearPermit($preparation, $control, $now, $preparation->preparation_status->value === 'needs_review' ? null : $now->addSeconds(10));
    }

    private function documentReadCount(RunFileSearchDocument $document): int
    {
        return $document->operations()->whereNull('intent_id')->whereIn('kind', ['get_operation', 'get_document'])
            ->whereHas('observations', fn ($query) => $query->where('state', 'dispatched'))->count();
    }

    private function documentDeadline(RunFileSearch $preparation, RunFileSearchDocument $document): CarbonImmutable
    {
        $deadline = $preparation->getAttribute('requested_at')->addSeconds($preparation->execution_policy_snapshot['preparation_window_seconds']);
        $start = $document->operations()->where('kind', 'start_upload')->where('state', 'dispatched')->oldest('id')->first();

        return $start === null ? $deadline : $deadline->min(CarbonImmutable::parse($start->created_at)->addSeconds(FileSearchTrial::requested() ? 600 : 300));
    }

    private function stopDocument(RunFileSearch $preparation, RunFileSearchDocument $document, CarbonImmutable $now, string $error): void
    {
        $document->forceFill(['status' => $document->status->value === 'pending' ? 'failed' : 'needs_review', 'error_code' => $error, 'updated_at' => $now])->save();
        $preparation->forceFill(['preparation_status' => 'needs_review', 'error_code' => $error, 'next_action_at' => null, 'updated_at' => $now])->save();
    }

    private function documentObserve(FileSearchOperation $intent, string $state, CarbonImmutable $now, ?string $error = null, ?string $resource = null, ?int $http = null): void
    {
        (new FileSearchOperation)->forceFill([
            'run_id' => $intent->run_id, 'run_document_id' => $intent->run_document_id, 'intent_id' => $intent->id,
            'event_key' => (string) Str::uuid(), 'subject_key' => 'document:'.$intent->run_document_id,
            'kind' => $intent->kind, 'state' => $state, 'remote_store_name' => $intent->getAttribute('remote_store_name'),
            'remote_resource_name' => $resource, 'error_code' => $error, 'http_status' => $http, 'created_at' => $now,
        ])->save();
    }
}
