<?php

namespace App\Services\FileSearch;

use App\Enums\FileSearchCleanupStatus;
use App\Models\AnalysisRun;
use App\Models\FileSearchOperation;
use App\Models\FileSearchProviderControl;
use App\Models\Project;
use App\Models\RunFileSearch;
use App\Models\RunScientificProcessing;
use App\Models\User;
use App\Services\Analysis\AnalysisConfiguration;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Throwable;

/** Manual D extension of the existing admission coordinator. No queue or transport of its own. */
trait CleansFileSearch
{
    public function cleanup(#[\SensitiveParameter] User $user, int $runId, bool $resume = false, bool $documentConsent = false): string
    {
        FileSearchSimulation::assertCleanupEnabled();
        $reference = RunFileSearch::query()->findOrFail($runId);
        Gate::forUser($user)->authorize('cleanup', $reference);
        if (in_array($reference->getAttribute('error_code'), [RunOneAdministrativeClosure::CLOSED, RunOneAdministrativeClosure::CLOSED_TWO, RunOneAdministrativeClosure::CLOSED_THREE], true)) {
            throw new FileSearchCoordinationException('administrative_closure_not_trial_cleanup');
        }
        FileSearchTrial::entry($runId, cleanup: true);
        if (app(FileSearchTrial::class)->signed() && $reference->cleanup_status === FileSearchCleanupStatus::NotRequested && $reference->getAttribute('ready_at') !== null) {
            // A crashed worker may have committed ready before writing A. Preserve it before D.
            app(FileSearchTrialEvidence::class)->capture($runId, 'A');
        }
        $started = app(FileSearchDocumentClock::class)->seconds();

        return $this->locks->exclusive((string) $reference->getAttribute('provider_project_key'), function ($lease) use ($user, $runId, $resume, $documentConsent, $started): string {
            $claim = $this->transaction(function () use ($user, $runId, $resume, $documentConsent, $lease): ?FileSearchClaim {
                [$preparation, $control, $now, $policy] = $this->cleanupContext($user, $runId, $lease);
                if ($preparation->cleanup_status === FileSearchCleanupStatus::Completed) {
                    return null;
                }
                if ($preparation->cleanup_status === FileSearchCleanupStatus::NotRequested) {
                    if ($resume) {
                        throw new FileSearchCoordinationException('cleanup_not_requested');
                    }
                    $attributes = ['cleanup_status' => 'pending', 'next_action_at' => null, 'updated_at' => $now];
                    if (! in_array($preparation->preparation_status->value, ['failed', 'cancelled'], true)) {
                        $attributes['preparation_status'] = 'cancelled';
                    }
                    $preparation->forceFill($attributes)->save();
                    $base = $preparation->getAttribute('verification_checkpoint') ?? [
                        'version' => 1, 'phase' => 'store', 'started_at' => $now->format('Y-m-d\TH:i:s\Z'),
                        'next_position' => 1, 'seen_run_document_ids' => [], 'next_page_token' => null,
                        'seen_page_token_hashes' => [], 'page_count' => 0, 'last_checked_at' => null,
                    ];
                    $base['cleanup'] = CleanupCheckpoint::initial();
                    $preparation->forceFill(['verification_checkpoint' => $base])->save();
                } elseif (! $resume) {
                    throw new FileSearchCoordinationException('cleanup_resume_required');
                }
                if (! $this->recoverCleanupPermit($preparation, $control, $now)) {
                    return null;
                }
                $checkpoint = $this->cleanupCheckpoint($preparation);
                // A fatal diagnostic cannot be cleared just by invoking --resume.
                if ($preparation->cleanup_status === FileSearchCleanupStatus::NeedsReview
                    && ! in_array($preparation->getAttribute('error_code'), ['cleanup_consent_required', 'cleanup_delete_uncertain', 'cleanup_resource_present', 'cleanup_read_lost', 'cleanup_provider_paused'], true)) {
                    return null;
                }
                try {
                    $this->cleanupProvenance($preparation);
                } catch (FileSearchCoordinationException $exception) {
                    $this->stopCleanup($preparation, $now, $exception->reason);

                    return null;
                }
                [$kind, $resource] = $this->cleanupStep($preparation, $checkpoint);
                if ($kind === 'delete_document' && ! $documentConsent) {
                    $this->stopCleanup($preparation, $now, 'cleanup_consent_required');

                    return null;
                }
                if ($kind === 'list_documents' && $checkpoint['page_count'] >= $policy['max_pages_per_verification']) {
                    $this->stopCleanup($preparation, $now, 'cleanup_inventory_incomplete');

                    return null;
                }
                if ($this->cleanupHasUnresolvedUploads($preparation)) {
                    $this->stopCleanup($preparation, $now, 'cleanup_upload_unresolved');

                    return null;
                }
                if ($control->getAttribute('pause_code') === 'provider_quota' && $control->getAttribute('paused_until')?->lte($now)) {
                    $control->forceFill(['pause_code' => null, 'paused_until' => null, 'updated_at' => $now])->save();
                }
                if (! $this->cleanupPauseAllows($preparation, $control, $checkpoint, $kind, $resource)) {
                    $this->stopCleanup($preparation, $now, 'cleanup_provider_paused');

                    return null;
                }
                if ($preparation->getAttribute('next_action_at')?->gt($now) || $control->getAttribute('next_request_at')?->gt($now)) {
                    return null;
                }
                $fingerprint = $this->cleanupRequestFingerprint($preparation, $checkpoint, $user, $kind, $resource);
                $intent = $preparation->operations()->whereNull('intent_id')->where('request_fingerprint', $fingerprint)->whereDoesntHave('observations')->first();
                try {
                    $this->capacity($control, $runId, $now, $policy, $intent === null ? 1 : 0, cleanup: true);
                } catch (FileSearchCoordinationException) {
                    // Keep the cursor and cleanup state resumable. Never restart the ordinary budget.
                    $preparation->forceFill(['next_action_at' => $now->addSeconds($policy['request_window_seconds']), 'updated_at' => $now])->save();

                    return null;
                }
                if ($intent === null) {
                    $intent = new FileSearchOperation;
                    $intent->forceFill(['run_id' => $runId, 'run_document_id' => $checkpoint['run_document_id'],
                        'event_key' => (string) Str::uuid(), 'subject_key' => $checkpoint['run_document_id'] === null ? 'store' : 'document:'.$checkpoint['run_document_id'],
                        'kind' => $kind, 'state' => 'prepared', 'remote_store_name' => $preparation->remote_store_name,
                        'remote_resource_name' => $resource, 'request_fingerprint' => $fingerprint, 'created_at' => $now])->save();
                }
                if ($preparation->cleanup_status !== FileSearchCleanupStatus::Running) {
                    $preparation->forceFill(['cleanup_status' => 'running', 'updated_at' => $now])->save();
                }
                if ($kind === 'delete_document') {
                    $document = $preparation->documents()->whereKey($checkpoint['run_document_id'])->lockForUpdate()->firstOrFail();
                    if ($document->status->value !== 'delete_pending') {
                        $document->forceFill(['status' => 'delete_pending', 'updated_at' => $now])->save();
                    }
                }
                $token = (string) Str::uuid();
                $preparation->forceFill(['lease_token' => $token, 'lease_expires_at' => $now->addSeconds(FileSearchTrial::leaseSeconds()), 'updated_at' => $now])->save();
                $control->forceFill(['busy_run_id' => $runId, 'busy_intent_id' => $intent->id, 'busy_token' => $token, 'busy_since' => $now, 'updated_at' => $now])->save();

                return new FileSearchClaim($runId, $intent->id, $token);
            });
            if ($claim === null) {
                return RunFileSearch::query()->findOrFail($runId)->cleanup_status->value;
            }
            try {
                $this->transaction(function () use ($user, $claim, $lease, $started, $documentConsent): void {
                    [$preparation, $control, $intent, $now, $policy] = $this->ownedCleanup($user, $claim, $lease, $started, sending: true);
                    if ($intent->observations()->exists() || ($intent->kind->value === 'delete_document' && ! $documentConsent)) {
                        throw new FileSearchCoordinationException('cleanup_dispatch_blocked');
                    }
                    $this->capacity($control, $claim->runId, $now, $policy, 0, cleanup: true);
                    $this->cleanupObserve($intent, 'dispatched', $now);
                    $control->forceFill(['next_request_at' => $now->addSeconds($policy['min_request_interval_seconds']), 'updated_at' => $now])->save();
                });
                // A failed/ambiguous barrier commit never reaches HTTP.
                [$preparation, , $intent] = $this->transaction(fn () => $this->ownedCleanup($user, $claim, $lease, $started, sending: true));
                $checkpoint = $this->cleanupCheckpoint($preparation);
                $gateway = new FileSearchGateway(AnalysisConfiguration::validate($preparation->run->configuration_snapshot)['indexing_profile'], $runId);
                $resource = $intent->getAttribute('remote_resource_name');
                $result = null;
                if ($intent->kind->value === 'delete_document') {
                    $gateway->deleteDocument($preparation->remote_store_name, $resource);
                } elseif ($intent->kind->value === 'delete_store') {
                    $gateway->deleteStore($resource);
                } else {
                    $result = match ($intent->kind->value) {
                        'get_store' => $gateway->getStore($resource),
                        'get_document' => $gateway->getDocument($preparation->remote_store_name, $resource),
                        'list_documents' => $gateway->listDocuments($preparation->remote_store_name, 20, $checkpoint['next_page_token']),
                        default => throw new FileSearchCoordinationException('cleanup_dispatch_blocked'),
                    };
                }
                $this->resolveCleanup($user, $claim, $lease, $started, $result);

                return $this->cleanupOutcome($runId);
            } catch (Throwable $exception) {
                // The canonical result wins over a lost commit acknowledgement.
                if (FileSearchOperation::query()->where('intent_id', $claim->intentId)->whereIn('state', ['confirmed', 'rejected', 'awaiting_remote'])->exists()
                    && RunFileSearch::query()->findOrFail($runId)->getAttribute('lease_token') === null) {
                    return $this->cleanupOutcome($runId);
                }
                try {
                    if ($exception instanceof FileSearchException && $exception->failure === FileSearchFailure::Http
                        && $exception->httpStatus === 404 && $exception->providerStatus === 'NOT_FOUND'
                        && FileSearchOperation::query()->whereKey($claim->intentId)->whereIn('kind', ['get_store', 'get_document'])->exists()) {
                        $this->resolveCleanup($user, $claim, $lease, $started, null, absent: true);

                        return $this->cleanupOutcome($runId);
                    } else {
                        $this->failCleanup($user, $claim, $lease, $exception);
                    }
                } catch (Throwable) {
                    // Preserve the barrier and occupied permit for explicit recovery.
                }

                return RunFileSearch::query()->findOrFail($runId)->cleanup_status->value;
            }
        });
    }

    private function cleanupOutcome(int $runId): string
    {
        $status = RunFileSearch::query()->findOrFail($runId)->cleanup_status;
        if ($status === FileSearchCleanupStatus::Completed && FileSearchTrial::requested()) {
            // Only after the canonical absence checkpoint has committed. Never grant another send.
            app(FileSearchTrial::class)->revoke($runId);
            if (app(FileSearchTrial::class)->signed()) {
                app(FileSearchTrialEvidence::class)->capture($runId, 'B');
            }
        }

        return $status === FileSearchCleanupStatus::Running ? 'advanced' : $status->value;
    }

    /** @return array{RunFileSearch, FileSearchProviderControl, CarbonImmutable, array<string, int|null>} */
    private function cleanupContext(User $user, int $runId, FileSearchProviderLease $lease): array
    {
        FileSearchSimulation::assertCleanupEnabled();
        $reference = AnalysisRun::query()->findOrFail($runId);
        Gate::forUser($user)->authorize('view', $reference);
        $this->locks->assertHeld((string) config('file_search.provider_project_key'), $lease);
        Project::query()->whereKey($reference->project_id)->lockForUpdate()->firstOrFail();
        AnalysisRun::query()->whereKey($runId)->lockForUpdate()->firstOrFail();
        $preparation = RunFileSearch::query()->whereKey($runId)->lockForUpdate()->firstOrFail();
        Gate::forUser($user)->authorize('cleanup', $preparation);
        $key = $preparation->getAttribute('provider_project_key');
        $this->locks->assertHeld((string) $key, $lease);
        $control = FileSearchProviderControl::query()->whereKey($key)->lockForUpdate()->firstOrFail();
        $scientific = RunScientificProcessing::query()->whereKey($runId)->lockForUpdate()->first();
        if ($scientific !== null && (in_array($scientific->status, ['waiting', 'active', 'interrupted', 'awaiting_p5_p6'], true)
            || ($scientific->lease_token !== null && $scientific->lease_expires_at?->gt($this->clock())))) {
            throw new FileSearchCoordinationException('scientific_processing_active');
        }
        $policy = OperationalPolicy::configured(config('file_search.provider_project_key'), config('file_search.operational_policy'));
        if ($key !== config('file_search.provider_project_key') || $preparation->getAttribute('requested_by_user_id') !== $user->id
            || OperationalPolicy::validate($preparation->execution_policy_snapshot) !== $policy || OperationalPolicy::validate($control->policy_snapshot) !== $policy) {
            throw new FileSearchCoordinationException('configuration');
        }
        LocalPreparationWork::configuration($preparation->run);

        return [$preparation, $control, $this->clock(), $policy];
    }

    /** @return array<string, mixed> */
    private function cleanupCheckpoint(RunFileSearch $preparation): array
    {
        $checkpoint = CleanupCheckpoint::validate($preparation->getAttribute('verification_checkpoint')['cleanup'] ?? null);
        if ($checkpoint['last_intent_id'] !== null) {
            $root = $preparation->operations()->whereKey($checkpoint['last_intent_id'])->whereNull('intent_id')->firstOrFail();
            $last = $root->observations()->latest('id')->first();
            if ($last === null || $last->getAttribute('request_fingerprint') !== CleanupCheckpoint::fingerprint($preparation, $checkpoint)) {
                throw new FileSearchCoordinationException('cleanup_checkpoint_conflict');
            }
        } elseif ($checkpoint !== CleanupCheckpoint::initial()) {
            throw new FileSearchCoordinationException('cleanup_checkpoint_conflict');
        }

        return $checkpoint;
    }

    private function cleanupProvenance(RunFileSearch $preparation): void
    {
        if (! ResourceNames::store($preparation->remote_store_name)
            || ! $preparation->operations()->where('kind', 'create_store')->where('state', 'confirmed')
                ->where('remote_store_name', $preparation->remote_store_name)->whereHas('intent', fn ($q) => $q->where('request_fingerprint', $this->fingerprint($preparation->run, $preparation)))->exists()) {
            throw new FileSearchCoordinationException('cleanup_store_unconfirmed');
        }
        foreach ($preparation->documents()->lockForUpdate()->get() as $document) {
            $selected = $document->runDocument;
            if ($selected->run_id !== $preparation->run_id || $selected->project_id !== $preparation->run->project_id) {
                throw new FileSearchCoordinationException('cleanup_document_unconfirmed');
            }
            $name = $document->getAttribute('remote_document_name');
            if ($name !== null && (! ResourceNames::document($name, $preparation->remote_store_name)
                || ! ResourceNames::operation($document->getAttribute('remote_operation_name'), $preparation->remote_store_name)
                || $document->getAttribute('remote_store_name') !== $preparation->remote_store_name
                || ! $document->operations()->where('kind', 'finish_upload')->where('state', 'confirmed')->where('remote_resource_name', $document->getAttribute('remote_operation_name'))->exists()
                || ! $document->operations()->where('kind', 'get_document')->where('state', 'confirmed')->where('remote_resource_name', $name)->exists())) {
                throw new FileSearchCoordinationException('cleanup_document_unconfirmed');
            }
        }
    }

    private function cleanupHasUnresolvedUploads(RunFileSearch $preparation): bool
    {
        return $preparation->operations()->whereNull('intent_id')->whereIn('kind', ['create_store', 'start_upload', 'finish_upload'])
            ->whereDoesntHave('observations', fn ($q) => $q->whereIn('state', ['confirmed', 'rejected']))->exists()
            || $preparation->documents()->whereNull('remote_document_name')->where(function ($q): void {
                $q->whereNotNull('remote_operation_name')->orWhereIn('status', ['uploading', 'indexing', 'needs_review']);
            })->exists();
    }

    /** @param array<string, mixed> $checkpoint
     * @return array{string, string}
     */
    private function cleanupStep(RunFileSearch $preparation, array $checkpoint): array
    {
        $phase = $checkpoint['phase'];
        $document = $checkpoint['run_document_id'] === null ? null : $preparation->documents()->whereKey($checkpoint['run_document_id'])->firstOrFail();
        $kind = match ($phase) {
            'store', 'store_absence' => 'get_store',
            'document_get', 'document_absence' => 'get_document',
            'document_delete' => 'delete_document',
            'inventory' => 'list_documents',
            'store_delete' => 'delete_store',
            default => throw new FileSearchCoordinationException('cleanup_checkpoint_conflict'),
        };
        if ($kind === 'delete_store' && ($checkpoint['page_count'] < 1 || $checkpoint['next_page_token'] !== null
            || $preparation->documents()->whereNotNull('remote_document_name')->where('status', '!=', 'deleted')->exists())) {
            throw new FileSearchCoordinationException('cleanup_inventory_incomplete');
        }

        return [$kind, $document?->getAttribute('remote_document_name') ?? $preparation->remote_store_name];
    }

    /** @param array<string, mixed> $checkpoint */
    private function cleanupPauseAllows(RunFileSearch $preparation, FileSearchProviderControl $control, array $checkpoint, string $kind, string $resource, ?int $ownIntentId = null): bool
    {
        if (in_array($kind, ['delete_document', 'delete_store'], true) && FileSearchOperation::query()->whereNull('intent_id')
            ->whereHas('preparation', fn ($q) => $q->where('provider_project_key', $control->getKey()))
            ->when($ownIntentId !== null, fn ($q) => $q->where('id', '!=', $ownIntentId))
            ->whereIn('kind', ['create_store', 'start_upload', 'finish_upload', 'delete_document', 'delete_store'])
            ->whereHas('observations', fn ($q) => $q->whereIn('state', ['dispatched', 'awaiting_remote', 'uncertain']))
            ->whereDoesntHave('observations', fn ($q) => $q->whereIn('state', ['confirmed', 'rejected']))->get()
            ->contains(fn ($root) => ! app(RunOneAdministrativeClosure::class)->verified($root->preparation))) {
            return false;
        }
        $pause = $control->getAttribute('pause_code');
        $pending = $checkpoint['pending_delete_intent_id'] === null ? null : $preparation->operations()->whereKey($checkpoint['pending_delete_intent_id'])
            ->whereNull('intent_id')->whereIn('kind', ['delete_document', 'delete_store'])->where('remote_resource_name', $resource)->first();
        $diagnostic = $pending !== null && in_array($kind, ['get_document', 'get_store'], true)
            && in_array($pending->observations()->latest('id')->first()?->state->value, ['uncertain', 'awaiting_remote'], true);

        return $pause === null || ($diagnostic && in_array($pause, ['cleanup_uncertain', 'store_uncertain', 'document_uncertain'], true));
    }

    /** @param array<string, mixed> $checkpoint */
    private function cleanupRequestFingerprint(RunFileSearch $preparation, array $checkpoint, User $user, string $kind, string $resource): string
    {
        return hash('sha256', json_encode(['checkpoint' => CleanupCheckpoint::fingerprint($preparation, $checkpoint),
            'actor' => $user->id, 'kind' => $kind, 'resource' => $resource, 'document_chunks' => $kind === 'delete_document'], JSON_THROW_ON_ERROR));
    }

    /** @return array{RunFileSearch, FileSearchProviderControl, FileSearchOperation, CarbonImmutable, array<string, int|null>} */
    private function ownedCleanup(User $user, FileSearchClaim $claim, FileSearchProviderLease $lease, float $started, bool $sending = false): array
    {
        [$preparation, $control, $now, $policy] = $this->cleanupContext($user, $claim->runId, $lease);
        $checkpoint = $this->cleanupCheckpoint($preparation);
        [$kind, $resource] = $this->cleanupStep($preparation, $checkpoint);
        $intent = $preparation->operations()->whereKey($claim->intentId)->whereNull('intent_id')->lockForUpdate()->firstOrFail();
        $required = $sending ? AnalysisConfiguration::validate($preparation->run->configuration_snapshot)['indexing_profile']['limits']['request_timeout_seconds'] + 5 : 0;
        if (! $claim->owns($preparation, $control) || $preparation->cleanup_status !== FileSearchCleanupStatus::Running
            || $preparation->getAttribute('lease_expires_at')->lte($now)
            || app(FileSearchDocumentClock::class)->seconds() - $started >= FileSearchTrial::logicalSeconds()
            || ($sending && (FileSearchTrial::logicalSeconds() - (app(FileSearchDocumentClock::class)->seconds() - $started) < $required
                || $now->diffInSeconds($preparation->getAttribute('lease_expires_at'), false) < $required))
            || $intent->getAttribute('request_fingerprint') !== $this->cleanupRequestFingerprint($preparation, $checkpoint, $user, $kind, $resource)
            || ! $this->cleanupPauseAllows($preparation, $control, $checkpoint, $kind, $resource, $intent->id)) {
            throw new FileSearchCoordinationException('cleanup_stale_claim');
        }
        $this->cleanupProvenance($preparation);
        if ($this->cleanupHasUnresolvedUploads($preparation)) {
            throw new FileSearchCoordinationException('cleanup_upload_unresolved');
        }

        return [$preparation, $control, $intent, $now, $policy];
    }

    /** @param RemoteStore|RemoteDocument|RemotePage<RemoteDocument>|null $result */
    private function resolveCleanup(User $user, FileSearchClaim $claim, FileSearchProviderLease $lease, float $started, RemoteStore|RemoteDocument|RemotePage|null $result, bool $absent = false): void
    {
        $this->transaction(function () use ($user, $claim, $lease, $started, $result, $absent): void {
            [$preparation, $control, $intent, $now] = $this->ownedCleanup($user, $claim, $lease, $started);
            if ($intent->observations()->latest('id')->first()?->state->value !== 'dispatched') {
                throw new FileSearchCoordinationException('cleanup_result_conflict');
            }
            $checkpoint = $this->cleanupCheckpoint($preparation);
            $phase = $checkpoint['phase'];
            $state = 'confirmed';
            $error = null;
            if (in_array($intent->kind->value, ['delete_document', 'delete_store'], true)) {
                if ($absent) {
                    throw new FileSearchCoordinationException('cleanup_requires_exact_get');
                }
                $state = 'awaiting_remote';
                $checkpoint['pending_delete_intent_id'] = $intent->id;
                $checkpoint['phase'] = $phase === 'document_delete' ? 'document_absence' : 'store_absence';
            } elseif ($phase === 'inventory') {
                if (! $result instanceof RemotePage) {
                    throw new FileSearchCoordinationException('cleanup_inventory_invalid');
                }
                if ($result->items !== []) {
                    $error = 'cleanup_inventory_not_empty';
                    $checkpoint['unexpected_document_names'] = array_map(fn ($document) => $document->name, $result->items);
                } else {
                    $checkpoint['page_count']++;
                    $checkpoint['next_page_token'] = $result->nextPageToken;
                    if ($result->nextPageToken === null) {
                        $checkpoint['phase'] = 'store_delete';
                    } else {
                        $hash = hash('sha256', $result->nextPageToken);
                        if (in_array($hash, $checkpoint['seen_page_token_hashes'], true)) {
                            $error = 'cleanup_pagination_cycle';
                        } else {
                            $checkpoint['seen_page_token_hashes'][] = $hash;
                        }
                    }
                }
            } elseif ($phase === 'store') {
                if ($absent) {
                    $error = 'cleanup_store_already_absent';
                } else {
                    $this->nextCleanupDocument($preparation, $checkpoint);
                }
            } elseif ($phase === 'document_get' && ! $absent) {
                $checkpoint['phase'] = 'document_delete';
            } elseif ($absent) {
                if ($checkpoint['pending_delete_intent_id'] !== null) {
                    $pending = $preparation->operations()->whereKey($checkpoint['pending_delete_intent_id'])->lockForUpdate()->firstOrFail();
                    if (! in_array($pending->observations()->latest('id')->first()?->state->value, ['awaiting_remote', 'uncertain'], true)
                        || $pending->getAttribute('remote_resource_name') !== $intent->getAttribute('remote_resource_name')) {
                        throw new FileSearchCoordinationException('cleanup_result_conflict');
                    }
                    $this->cleanupObserve($pending, 'confirmed', $now, 'cleanup_absence_confirmed', 404);
                }
                $checkpoint['pending_delete_intent_id'] = null;
                if ($phase === 'store_absence') {
                    $checkpoint['phase'] = 'completed';
                } else {
                    $document = $preparation->documents()->whereKey($checkpoint['run_document_id'])->lockForUpdate()->firstOrFail();
                    if ($document->status->value !== 'delete_pending') {
                        $document->forceFill(['status' => 'delete_pending', 'updated_at' => $now])->save();
                    }
                    $document->forceFill(['status' => 'deleted', 'deleted_at' => $now, 'updated_at' => $now])->save();
                    $this->nextCleanupDocument($preparation, $checkpoint);
                }
            } else {
                $error = 'cleanup_resource_present';
            }
            $checkpoint['last_intent_id'] = $intent->id;
            // DTO/void gateway results do not expose the success status; do not invent 200.
            $this->cleanupObserve($intent, $state, $now, $error, $absent ? 404 : null, CleanupCheckpoint::fingerprint($preparation, $checkpoint));
            // Event handlers or a revoked lease must not publish a stale result.
            [$fresh, $freshControl, $instant] = $this->cleanupContext($user, $claim->runId, $lease);
            if (! $claim->owns($fresh, $freshControl) || $fresh->getAttribute('lease_expires_at')->lte($instant)
                || app(FileSearchDocumentClock::class)->seconds() - $started >= FileSearchTrial::logicalSeconds()) {
                throw new FileSearchCoordinationException('cleanup_stale_claim');
            }
            $base = $preparation->getAttribute('verification_checkpoint');
            $base['cleanup'] = $checkpoint;
            $preparation->forceFill(['verification_checkpoint' => $base, 'updated_at' => $now]);
            if ($error !== null) {
                $this->stopCleanup($preparation, $now, $error);
            } elseif ($checkpoint['phase'] === 'completed') {
                $preparation->forceFill(['cleanup_status' => 'completed', 'cleaned_at' => $now]);
            }
            $this->clearPermit($preparation, $control, $now, $checkpoint['phase'] === 'completed' || $error !== null ? null : $control->getAttribute('next_request_at'));
        });
    }

    /** @param array<string, mixed> $checkpoint */
    private function nextCleanupDocument(RunFileSearch $preparation, array &$checkpoint): void
    {
        $next = $preparation->documents()->whereNotNull('remote_document_name')->where('status', '!=', 'deleted')->orderBy('run_document_id')->first();
        $checkpoint['run_document_id'] = $next?->run_document_id;
        $checkpoint['phase'] = $next === null ? 'inventory' : 'document_get';
    }

    private function cleanupObserve(FileSearchOperation $intent, string $state, CarbonImmutable $now, ?string $error = null, ?int $http = null, ?string $fingerprint = null): void
    {
        (new FileSearchOperation)->forceFill(['run_id' => $intent->run_id, 'run_document_id' => $intent->run_document_id,
            'intent_id' => $intent->id, 'event_key' => (string) Str::uuid(), 'subject_key' => $intent->getAttribute('subject_key'),
            'kind' => $intent->kind, 'state' => $state, 'remote_store_name' => $intent->getAttribute('remote_store_name'),
            'remote_resource_name' => $intent->getAttribute('remote_resource_name'), 'error_code' => $error,
            'http_status' => $http, 'request_fingerprint' => $fingerprint, 'created_at' => $now])->save();
    }

    private function stopCleanup(RunFileSearch $preparation, CarbonImmutable $now, string $error): void
    {
        $preparation->forceFill(['cleanup_status' => 'needs_review', 'error_code' => $error, 'next_action_at' => null, 'updated_at' => $now])->save();
    }

    private function failCleanup(User $user, FileSearchClaim $claim, FileSearchProviderLease $lease, Throwable $exception): void
    {
        $this->transaction(function () use ($user, $claim, $lease, $exception): void {
            [$preparation, $control, $now] = $this->cleanupContext($user, $claim->runId, $lease);
            if (! $claim->owns($preparation, $control)) {
                throw new FileSearchCoordinationException('cleanup_stale_claim');
            }
            $intent = $preparation->operations()->whereKey($claim->intentId)->lockForUpdate()->firstOrFail();
            $this->classifyCleanupLoss($preparation, $control, $intent, $now, $exception instanceof FileSearchException ? $exception : null);
            $this->clearPermit($preparation, $control, $now, null);
        });
    }

    private function classifyCleanupLoss(RunFileSearch $preparation, FileSearchProviderControl $control, FileSearchOperation $intent, CarbonImmutable $now, ?FileSearchException $failure = null): void
    {
        $last = $intent->observations()->latest('id')->first();
        if ($last === null) {
            return; // No barrier: the prepared root remains reusable.
        }
        if ($last->state->value !== 'dispatched') {
            throw new FileSearchCoordinationException('cleanup_result_conflict');
        }
        $checkpoint = $this->cleanupCheckpoint($preparation);
        $mutation = in_array($intent->kind->value, ['delete_document', 'delete_store'], true);
        $uncertain = $mutation && ($failure === null || $failure->outcomeUncertain);
        $invalidRead = ! $mutation && $failure !== null && in_array($failure->failure, [FileSearchFailure::Validation, FileSearchFailure::MalformedResponse, FileSearchFailure::ResponseLimit], true);
        $error = $uncertain ? 'cleanup_delete_uncertain' : ($mutation ? 'cleanup_delete_rejected'
            : ($invalidRead ? 'cleanup_read_invalid' : 'cleanup_read_lost'));
        if ($uncertain) {
            $checkpoint['pending_delete_intent_id'] = $intent->id;
            $checkpoint['phase'] = $intent->kind->value === 'delete_document' ? 'document_absence' : 'store_absence';
            if ($control->getAttribute('pause_code') === null) {
                $control->forceFill(['pause_code' => 'cleanup_uncertain', 'paused_until' => null, 'updated_at' => $now])->save();
            }
        }
        if ($failure !== null && in_array($failure->failure, [FileSearchFailure::Authentication, FileSearchFailure::Quota], true)) {
            if (in_array($control->getAttribute('pause_code'), ['cleanup_uncertain', 'store_uncertain', 'document_uncertain'], true)) {
                // Authentication/quota also block diagnostics; never shorten the prior indefinite hold.
                $control->forceFill(['pause_code' => $failure->failure === FileSearchFailure::Authentication ? 'provider_authentication' : 'provider_quota',
                    'paused_until' => null, 'updated_at' => $now])->save();
            } else {
                $this->pause($control, $now, $failure);
            }
        }
        $checkpoint['last_intent_id'] = $intent->id;
        $this->cleanupObserve($intent, $uncertain ? 'uncertain' : 'rejected', $now, $error, $failure?->httpStatus, CleanupCheckpoint::fingerprint($preparation, $checkpoint));
        $base = $preparation->getAttribute('verification_checkpoint');
        $base['cleanup'] = $checkpoint;
        $preparation->forceFill(['verification_checkpoint' => $base]);
        $this->stopCleanup($preparation, $now, $error);
    }

    private function recoverCleanupPermit(RunFileSearch $preparation, FileSearchProviderControl $control, CarbonImmutable $now): bool
    {
        if ($control->getAttribute('busy_token') !== null || $preparation->getAttribute('lease_token') !== null) {
            $intent = $preparation->operations()->whereKey($control->getAttribute('busy_intent_id'))->whereNull('intent_id')->lockForUpdate()->first();
            if ($intent === null || $preparation->getAttribute('lease_expires_at')?->gt($now)
                || ! (new FileSearchClaim($preparation->run_id, $intent->id, (string) $preparation->getAttribute('lease_token')))->owns($preparation, $control)) {
                return false;
            }
            if (in_array($intent->kind->value, ['delete_document', 'delete_store'], true)
                || $intent->getAttribute('request_fingerprint') === $this->cleanupRequestFingerprint($preparation, $this->cleanupCheckpoint($preparation), $preparation->run->project->user,
                    $intent->kind->value, (string) $intent->getAttribute('remote_resource_name'))) {
                $this->classifyCleanupLoss($preparation, $control, $intent, $now);
            } else {
                $last = $intent->observations()->latest('id')->first();
                if ($last?->state->value === 'dispatched') {
                    $read = in_array($intent->kind->value, ['get_store', 'get_document', 'get_operation', 'list_documents'], true);
                    $this->cleanupObserve($intent, $read ? 'rejected' : 'uncertain', $now, 'cleanup_prior_work_interrupted');
                    if (! $read && $control->getAttribute('pause_code') === null) {
                        $control->forceFill(['pause_code' => 'document_uncertain', 'paused_until' => null, 'updated_at' => $now])->save();
                    }
                }
            }
            $this->clearPermit($preparation, $control, $now, null);
        }

        return true;
    }
}
