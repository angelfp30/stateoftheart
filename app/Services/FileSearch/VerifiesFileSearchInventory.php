<?php

namespace App\Services\FileSearch;

use App\Models\AnalysisRun;
use App\Models\FileSearchOperation;
use App\Models\FileSearchProviderControl;
use App\Models\RunFileSearch;
use App\Services\Analysis\AnalysisConfiguration;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Throwable;

/** C6 extension of the existing coordinator. One journalled GET per job. */
trait VerifiesFileSearchInventory
{
    // Four additional dispatched reads across store confirmation and inventory.
    private const INVENTORY_LOST_READ_MARGIN = 4;

    private function inventoryCandidate(int $runId): bool
    {
        $preparation = RunFileSearch::query()->find($runId);

        return $preparation !== null && ($preparation->getRawOriginal('verification_checkpoint') !== null
            || ($preparation->preparation_status->value === 'indexing'
                && ($preparation->getAttribute('next_action_at') === null
                    || ! $preparation->documents()->where('status', '!=', 'active')->exists())));
    }

    /** No PDF streams here: only immutable snapshots and confirmed remote bindings.
     * @return array{AnalysisRun, RunFileSearch, FileSearchProviderControl, CarbonImmutable, array<string, int|null>}
     */
    private function inventoryContext(int $runId, FileSearchProviderLease $lease, bool $diagnose = false): array
    {
        FileSearchSimulation::assertInventoryEnabled();
        $reference = RunFileSearch::query()->findOrFail($runId);
        $context = $this->locked($reference->run->project->user, $runId, $lease,
            admission: false, recovery: true, documents: true, verification: true);
        [$run, $preparation, , $now] = $context;
        $selection = $run->runDocuments()->get();
        $snapshots = $selection->map->only(['project_id', 'document_id', 'sha256_snapshot', 'original_name_snapshot', 'size_snapshot', 'mime_snapshot', 'position'])->all();
        $fingerprint = hash('sha256', json_encode([
            'fingerprint_version' => 1, 'project_id' => $run->project_id, 'topic' => $run->topic_snapshot,
            'configuration' => AnalysisConfiguration::validate($run->configuration_snapshot), 'documents' => $snapshots,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $names = [];
        foreach ($selection as $offset => $selected) {
            $document = $preparation->documents()->whereKey($selected->id)->lockForUpdate()->first();
            if ($selected->position !== $offset + 1 || $selected->project_id !== $run->project_id || $document === null
                || $document->status->value !== 'active' || $document->getAttribute('error_code') !== null
                || $document->getAttribute('provider_state') !== 'STATE_ACTIVE'
                || $document->getAttribute('remote_store_name') !== $preparation->remote_store_name
                || ! ResourceNames::document($document->getAttribute('remote_document_name'), $preparation->remote_store_name)
                || ! ResourceNames::operation($document->getAttribute('remote_operation_name'), $preparation->remote_store_name)
                || ! $document->operations()->where('kind', 'finish_upload')->where('state', 'confirmed')
                    ->where('remote_resource_name', $document->getAttribute('remote_operation_name'))->exists()
                || ! $document->operations()->where('kind', 'get_document')->where('state', 'confirmed')
                    ->where('remote_resource_name', $document->getAttribute('remote_document_name'))->exists()
                || in_array($document->getAttribute('remote_document_name'), $names, true)) {
                if (! $diagnose) {
                    throw new FileSearchCoordinationException('verification_selection_conflict');
                }
                $this->stopInventory($preparation, $now, 'verification_selection_conflict');

                return $context;
            }
            $names[] = $document->getAttribute('remote_document_name');
        }
        if (! hash_equals($run->input_fingerprint, $fingerprint) || ! $this->documentProfile($preparation)
            || $preparation->getAttribute('error_code') !== null || $run->started_at !== null
            || $preparation->operations()->whereNull('intent_id')->whereNotIn('kind', ['get_store', 'list_documents'])
                ->whereDoesntHave('observations', fn ($query) => $query->whereIn('state', ['confirmed', 'rejected']))->exists()) {
            if (! $diagnose) {
                throw new FileSearchCoordinationException('verification_selection_conflict');
            }
            $this->stopInventory($preparation, $now, 'verification_selection_conflict');
        }

        return $context;
    }

    /** Called in the last activation's transaction, before its permit is released. */
    private function initializeInventory(RunFileSearch $preparation, FileSearchProviderControl $control, CarbonImmutable $now): void
    {
        FileSearchSimulation::assertInventoryEnabled();
        if ($preparation->getRawOriginal('verification_checkpoint') === null) {
            $preparation->forceFill(['verification_checkpoint' => [
                'version' => 1, 'phase' => 'store', 'started_at' => $now->format('Y-m-d\TH:i:s\Z'),
                'next_position' => 1, 'seen_run_document_ids' => [], 'next_page_token' => null,
                'seen_page_token_hashes' => [], 'page_count' => 0, 'last_checked_at' => null,
            ]]);
        }
        $preparation->forceFill(['next_action_at' => $this->documentContinuationAt($preparation, $control, $now->addSecond()), 'updated_at' => $now]);
    }

    private function stopInventory(RunFileSearch $preparation, CarbonImmutable $now, string $code): void
    {
        $preparation->forceFill(['preparation_status' => 'needs_review', 'error_code' => $code,
            'next_action_at' => null, 'updated_at' => $now])->save();
    }

    public function scheduleInventory(int $runId, bool $recover = false): bool
    {
        FileSearchTrial::entry($runId);
        FileSearchSimulation::assertInventoryEnabled();
        $reference = RunFileSearch::query()->findOrFail($runId);
        try {
            $scheduled = $this->locks->exclusive($reference->getAttribute('provider_project_key'), function ($lease) use ($runId, $recover): bool {
                return $this->transaction(function () use ($runId, $recover, $lease): bool {
                    [, $preparation, $control, $now] = $this->inventoryContext($runId, $lease, diagnose: true);
                    $recovered = $this->recoverInventoryPermit($preparation, $control, $now);
                    if ($control->getAttribute('pause_code') === 'provider_quota' && $control->getAttribute('paused_until')?->lte($now)) {
                        $control->forceFill(['pause_code' => null, 'paused_until' => null, 'updated_at' => $now])->save();
                    }
                    if ($preparation->preparation_status->value !== 'indexing' || $preparation->getAttribute('lease_token') !== null
                        || $control->getAttribute('busy_token') !== null || $control->getAttribute('pause_code') !== null
                        || ($recover && ! $recovered && $preparation->getAttribute('next_action_at')?->gt($now))) {
                        return false;
                    }
                    $this->initializeInventory($preparation, $control, $now);
                    if ($recovered) {
                        $preparation->forceFill(['next_action_at' => $this->documentContinuationAt($preparation, $control, $now->addSeconds(10))]);
                    }
                    $preparation->save();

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

    /** Remaining worst-case pages plus four failed/lost reads must fit at admission.
     * @param  array<string, int|null>  $policy
     */
    private function inventoryBudget(RunFileSearch $preparation, FileSearchProviderControl $control, CarbonImmutable $now, array $policy): void
    {
        $checkpoint = $preparation->getAttribute('verification_checkpoint');
        if (! is_int($checkpoint['page_count']) || ! is_int($policy['max_pages_per_verification'])) {
            throw new FileSearchCoordinationException('verification_checkpoint_conflict');
        }
        $reads = $preparation->operations()->whereNull('intent_id')->whereIn('kind', ['get_store', 'list_documents'])
            ->whereHas('observations', fn ($query) => $query->where('state', 'dispatched'))->count();
        $confirmed = $preparation->operations()->whereIn('kind', ['get_store', 'list_documents'])->where('state', 'confirmed')->count();
        $lost = $reads - $confirmed;
        if ($lost > self::INVENTORY_LOST_READ_MARGIN) {
            throw new FileSearchCoordinationException('verification_reads_exhausted');
        }
        if ($checkpoint['phase'] === 'inventory' && $checkpoint['page_count'] >= $policy['max_pages_per_verification']) {
            throw new FileSearchCoordinationException('verification_pages_exhausted');
        }
        $remaining = ($checkpoint['phase'] === 'store' ? 1 : 0)
            + $policy['max_pages_per_verification'] - $checkpoint['page_count']
            + self::INVENTORY_LOST_READ_MARGIN - $lost;
        // Full logical job (55 s) plus the longest continuation delay (10 s).
        $deadline = $preparation->getAttribute('requested_at')->addSeconds($policy['preparation_window_seconds']);
        if ($now->diffInSeconds($deadline, false) < $remaining * (FileSearchTrial::requested() ? 100 : 65)) {
            throw new FileSearchCoordinationException('verification_window_exhausted');
        }
        $prepared = (int) $preparation->operations()->whereNull('intent_id')
            ->where('kind', $checkpoint['phase'] === 'store' ? 'get_store' : 'list_documents')
            ->where('request_fingerprint', VerificationCheckpoint::fingerprint($preparation, $checkpoint))->whereDoesntHave('observations')->exists();
        $this->capacity($control, $preparation->run_id, $now, $policy, max(0, $remaining - $prepared), diagnostic: true);
    }

    public function advanceInventory(int $runId): bool
    {
        FileSearchTrial::entry($runId);
        FileSearchSimulation::assertInventoryEnabled();
        $reference = RunFileSearch::query()->findOrFail($runId);
        if ($reference->preparation_status->value !== 'indexing' || $reference->getAttribute('next_action_at') === null) {
            return false;
        }
        $started = app(FileSearchDocumentClock::class)->seconds();
        $previousNext = $reference->getRawOriginal('next_action_at');
        try {
            $advanced = $this->locks->exclusive($reference->getAttribute('provider_project_key'), function ($lease) use ($runId, $started): bool {
                $claim = $this->transaction(function () use ($runId, $lease): ?FileSearchClaim {
                    [, $preparation, $control, $now, $policy] = $this->inventoryContext($runId, $lease, diagnose: true);
                    $this->recoverInventoryPermit($preparation, $control, $now);
                    if ($preparation->preparation_status->value !== 'indexing' || $preparation->getAttribute('lease_token') !== null
                        || $control->getAttribute('busy_token') !== null || $preparation->getAttribute('next_action_at')?->gt($now)) {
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
                    try {
                        $this->inventoryBudget($preparation, $control, $now, $policy);
                    } catch (FileSearchCoordinationException $exception) {
                        $this->stopInventory($preparation, $now, $exception->reason);

                        return null;
                    }
                    $checkpoint = $preparation->getAttribute('verification_checkpoint');
                    try {
                        if ($checkpoint['phase'] === 'inventory') {
                            VerificationCheckpoint::assertEvidence($preparation);
                        } elseif ($checkpoint['phase'] !== 'store' || $checkpoint['last_checked_at'] !== null
                            || $checkpoint['next_position'] !== 1 || $preparation->operations()
                                ->whereIn('kind', ['get_store', 'list_documents'])->where('state', 'confirmed')->exists()) {
                            throw new FileSearchCoordinationException('verification_checkpoint_conflict');
                        }
                    } catch (Throwable) {
                        $this->stopInventory($preparation, $now, 'verification_checkpoint_conflict');

                        return null;
                    }
                    $kind = $checkpoint['phase'] === 'store' ? 'get_store' : 'list_documents';
                    $fingerprint = VerificationCheckpoint::fingerprint($preparation, $checkpoint);
                    $intent = $preparation->operations()->whereNull('intent_id')->where('kind', $kind)->whereDoesntHave('observations')->first();
                    if ($intent !== null && $intent->getAttribute('request_fingerprint') !== $fingerprint) {
                        throw new FileSearchCoordinationException('verification_checkpoint_conflict');
                    }
                    if ($intent === null) {
                        $intent = new FileSearchOperation;
                        $intent->forceFill(['run_id' => $runId, 'event_key' => (string) Str::uuid(), 'subject_key' => 'store',
                            'kind' => $kind, 'state' => 'prepared', 'remote_store_name' => $preparation->remote_store_name,
                            'remote_resource_name' => $preparation->remote_store_name, 'request_fingerprint' => $fingerprint, 'created_at' => $now])->save();
                    }
                    $token = (string) Str::uuid();
                    $preparation->forceFill(['lease_token' => $token, 'lease_expires_at' => $now->addSeconds(FileSearchTrial::leaseSeconds())
                        ->min($preparation->getAttribute('requested_at')->addSeconds($policy['preparation_window_seconds'])), 'updated_at' => $now])->save();
                    $control->forceFill(['busy_run_id' => $runId, 'busy_intent_id' => $intent->id, 'busy_token' => $token, 'busy_since' => $now, 'updated_at' => $now])->save();

                    return new FileSearchClaim($runId, $intent->id, $token);
                });
                if ($claim === null) {
                    return false;
                }
                try {
                    $this->transaction(function () use ($claim, $lease, $started): void {
                        [$preparation, $control, $intent, $now] = $this->ownedInventory($claim, $lease, $started);
                        if ($intent->observations()->exists() || $control->getAttribute('next_request_at')?->gt($now)) {
                            throw new FileSearchCoordinationException('verification_dispatch_blocked');
                        }
                        $this->inventoryObserve($intent, 'dispatched', $now);
                        $control->forceFill(['next_request_at' => $now->addSecond(), 'updated_at' => $now])->save();
                    });
                    $this->transaction(fn () => $this->ownedInventory($claim, $lease, $started));
                    $preparation = RunFileSearch::query()->findOrFail($runId);
                    $checkpoint = $preparation->getAttribute('verification_checkpoint');
                    $gateway = new FileSearchGateway(AnalysisConfiguration::validate($preparation->run->configuration_snapshot)['indexing_profile'], $runId);
                    $received = $checkpoint['phase'] === 'store' ? $gateway->getStore($preparation->remote_store_name)
                        : $gateway->listDocuments($preparation->remote_store_name, 20, $checkpoint['next_page_token']);
                    $this->resolveInventory($claim, $lease, $started, $received);

                    return true;
                } catch (Throwable $exception) {
                    // A committed result is canonical even if the commit acknowledgement was lost.
                    if (FileSearchOperation::query()->where('intent_id', $claim->intentId)->whereIn('state', ['confirmed', 'rejected'])->exists()
                        && RunFileSearch::query()->findOrFail($runId)->getAttribute('lease_token') === null) {
                        return true;
                    }
                    try {
                        $this->failInventory($claim, $lease, $exception);
                    } catch (Throwable) {
                        // Durable barrier and occupied permit survive until explicit recovery.
                    }

                    return false;
                }
            });
            if ($advanced || RunFileSearch::query()->findOrFail($runId)->getRawOriginal('next_action_at') !== $previousNext) {
                $this->dispatchDocumentContinuation($runId);
            }

            return $advanced;
        } catch (Throwable) {
            throw new FileSearchCoordinationException('inventory_preparation_blocked');
        }
    }

    /** @return array{RunFileSearch, FileSearchProviderControl, FileSearchOperation, CarbonImmutable} */
    private function ownedInventory(FileSearchClaim $claim, FileSearchProviderLease $lease, float $started): array
    {
        [, $preparation, $control, $now] = $this->inventoryContext($claim->runId, $lease);
        $intent = FileSearchOperation::query()->whereKey($claim->intentId)->lockForUpdate()->firstOrFail();
        if (! $claim->owns($preparation, $control) || $preparation->preparation_status->value !== 'indexing'
            || $preparation->getAttribute('lease_expires_at')->lte($now) || $control->getAttribute('pause_code') !== null
            || $intent->run_id !== $claim->runId || $intent->intent_id !== null || $intent->run_document_id !== null
            || ! in_array($intent->kind->value, ['get_store', 'list_documents'], true)
            || $intent->getAttribute('request_fingerprint') !== VerificationCheckpoint::fingerprint($preparation, $preparation->getAttribute('verification_checkpoint'))
            || app(FileSearchDocumentClock::class)->seconds() - $started > FileSearchTrial::logicalSeconds() - 20
            || $now->diffInSeconds($preparation->getAttribute('lease_expires_at'), false) < 20) {
            throw new FileSearchCoordinationException('verification_stale_claim');
        }

        return [$preparation, $control, $intent, $now];
    }

    /** @param RemoteStore|RemotePage<RemoteDocument> $received */
    private function resolveInventory(FileSearchClaim $claim, FileSearchProviderLease $lease, float $started, #[\SensitiveParameter] RemoteStore|RemotePage $received): void
    {
        $this->transaction(function () use ($claim, $lease, $started, $received): void {
            [$preparation, $control, $intent, $now] = $this->ownedInventory($claim, $lease, $started);
            $checkpoint = $preparation->getAttribute('verification_checkpoint');
            if ($intent->observations()->latest('id')->first()?->state->value !== 'dispatched') {
                throw new FileSearchCoordinationException('verification_result_conflict');
            }
            $complete = false;
            if ($received instanceof RemoteStore) {
                if ($checkpoint['phase'] !== 'store' || $received->name !== $preparation->remote_store_name) {
                    throw new FileSearchCoordinationException('verification_store_conflict');
                }
                $checkpoint['phase'] = 'inventory';
            } else {
                VerificationCheckpoint::assertEvidence($preparation);
                foreach ($received->items as $remote) {
                    $document = $preparation->documents()->where('remote_document_name', $remote->name)->first();
                    if ($document === null || $remote->providerState !== 'STATE_ACTIVE'
                        || in_array($document->run_document_id, $checkpoint['seen_run_document_ids'], true)) {
                        throw new FileSearchCoordinationException('verification_inventory_conflict');
                    }
                    $checkpoint['seen_run_document_ids'][] = $document->run_document_id;
                }
                $checkpoint['page_count']++;
                $checkpoint['next_page_token'] = $received->nextPageToken;
                if ($received->nextPageToken !== null) {
                    $hash = hash('sha256', $received->nextPageToken);
                    if (in_array($hash, $checkpoint['seen_page_token_hashes'], true)) {
                        throw new FileSearchCoordinationException('verification_pagination_cycle');
                    }
                    $checkpoint['seen_page_token_hashes'][] = $hash;
                    if ($checkpoint['page_count'] >= $preparation->execution_policy_snapshot['max_pages_per_verification']) {
                        throw new FileSearchCoordinationException('verification_pages_exhausted');
                    }
                } else {
                    $ids = $preparation->run->runDocuments()->pluck('id')->all();
                    if (count($ids) !== count($checkpoint['seen_run_document_ids']) || array_diff($ids, $checkpoint['seen_run_document_ids']) !== []) {
                        throw new FileSearchCoordinationException('verification_inventory_missing');
                    }
                    $checkpoint['next_position'] = count($ids) + 1;
                    $complete = true;
                }
            }
            $checkpoint['last_checked_at'] = $now->format('Y-m-d\TH:i:s\Z');
            $this->inventoryObserve($intent, 'confirmed', $now, fingerprint: VerificationCheckpoint::fingerprint($preparation, $checkpoint));
            // Recheck ownership after journal events, before publishing checkpoint/readiness.
            [$preparation, $control] = $this->ownedInventory($claim, $lease, $started);
            $preparation->forceFill(['verification_checkpoint' => $checkpoint, 'updated_at' => $now]);
            if ($complete) {
                VerificationCheckpoint::assertEvidence($preparation, complete: true);
                $preparation->forceFill(['preparation_status' => 'ready', 'ready_at' => $now]);
            }
            $expires = $preparation->getAttribute('lease_expires_at');
            $this->clearPermit($preparation, $control, $now, $complete ? null : $now->addSecond());
            $this->locks->assertHeld($preparation->getAttribute('provider_project_key'), $lease);
            if ($expires->lte($this->clock()) || app(FileSearchDocumentClock::class)->seconds() - $started >= FileSearchTrial::logicalSeconds()) {
                throw new FileSearchCoordinationException('verification_stale_claim');
            }
        });
    }

    private function inventoryObserve(FileSearchOperation $intent, string $state, CarbonImmutable $now, ?string $error = null, ?int $http = null, ?string $fingerprint = null): void
    {
        (new FileSearchOperation)->forceFill(['run_id' => $intent->run_id, 'intent_id' => $intent->id,
            'event_key' => (string) Str::uuid(), 'subject_key' => 'store', 'kind' => $intent->kind, 'state' => $state,
            'remote_store_name' => $intent->getAttribute('remote_store_name'), 'remote_resource_name' => $intent->getAttribute('remote_store_name'),
            'request_fingerprint' => $fingerprint, 'error_code' => $error, 'http_status' => $http, 'created_at' => $now])->save();
    }

    private function failInventory(FileSearchClaim $claim, FileSearchProviderLease $lease, Throwable $exception): void
    {
        $this->transaction(function () use ($claim, $lease, $exception): void {
            [, $preparation, $control, $now] = $this->inventoryContext($claim->runId, $lease);
            if (! $claim->owns($preparation, $control)) {
                throw new FileSearchCoordinationException('verification_stale_claim');
            }
            $intent = FileSearchOperation::query()->whereKey($claim->intentId)->lockForUpdate()->firstOrFail();
            $last = $intent->observations()->latest('id')->first();
            if ($last === null || $last->state->value === 'dispatched') {
                $this->inventoryObserve($intent, 'rejected', $now, $last === null ? 'verification_read_not_sent' : 'verification_read_lost',
                    $exception instanceof FileSearchException ? $exception->httpStatus : null);
            } else {
                throw new FileSearchCoordinationException('verification_result_conflict');
            }
            $retry = ! ($exception instanceof FileSearchException)
                || in_array($exception->failure, [FileSearchFailure::Transport, FileSearchFailure::Quota], true)
                || ($exception->failure === FileSearchFailure::Http && $exception->httpStatus >= 500);
            if ($exception instanceof FileSearchCoordinationException) {
                $retry = $exception->reason === 'transaction_failed';
            }
            if ($exception instanceof FileSearchException) {
                $this->pause($control, $now, $exception);
            }
            if (! $retry) {
                $this->stopInventory($preparation, $now, $exception instanceof FileSearchCoordinationException ? $exception->reason : 'verification_read_invalid');
            }
            $next = $retry ? $now->addSeconds(10) : null;
            if ($next !== null && $control->getAttribute('paused_until') !== null) {
                $next = $next->max($control->getAttribute('paused_until'));
            }
            $this->clearPermit($preparation, $control, $now, $next);
        });
    }

    private function recoverInventoryPermit(RunFileSearch $preparation, FileSearchProviderControl $control, CarbonImmutable $now): bool
    {
        if ($preparation->getAttribute('lease_token') !== null
            && ($preparation->getAttribute('lease_expires_at')->gt($now)
                || $control->getAttribute('busy_run_id') !== $preparation->run_id
                || $control->getAttribute('busy_token') !== $preparation->getAttribute('lease_token'))) {
            return false;
        }
        if ($control->getAttribute('busy_token') !== null && $control->getAttribute('busy_run_id') !== $preparation->run_id) {
            return false;
        }
        $recovered = false;
        foreach ($preparation->operations()->whereNull('intent_id')->whereIn('kind', ['get_store', 'list_documents'])->lockForUpdate()->get() as $intent) {
            if ($intent->observations()->latest('id')->first()?->state->value === 'dispatched') {
                $this->inventoryObserve($intent, 'rejected', $now, 'verification_read_lost');
                $recovered = true;
            }
        }
        if ($preparation->getAttribute('lease_token') !== null) {
            $this->clearPermit($preparation, $control, $now, $now->addSeconds(10));
            $recovered = true;
        } elseif ($recovered) {
            $preparation->forceFill(['next_action_at' => $this->documentContinuationAt($preparation, $control, $now->addSeconds(10)), 'updated_at' => $now])->save();
        }

        return $recovered;
    }
}
