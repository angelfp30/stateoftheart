<?php

namespace App\Services\FileSearch;

use App\Enums\FileSearchCleanupStatus;
use App\Enums\FileSearchOperationState;
use App\Enums\FileSearchPreparationStatus;
use App\Models\AnalysisRun;
use App\Models\FileSearchOperation;
use App\Models\FileSearchProviderControl;
use App\Models\Project;
use App\Models\RunFileSearch;
use App\Models\User;
use App\Services\Analysis\AnalysisConfiguration;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Throwable;

final class FileSearchAdmission
{
    use CleansFileSearch;
    use PreparesFileSearchDocuments;
    use VerifiesFileSearchInventory;

    // Technical ownership window only; no worker termination or provider quota guarantee.
    public const LEASE_SECONDS = 75;

    public function __construct(private FileSearchProviderLock $locks) {}

    public function claim(#[\SensitiveParameter] User $user, int $runId, #[\SensitiveParameter] FileSearchProviderLease $lease): FileSearchClaim
    {
        FileSearchTrial::entry($runId);

        return $this->transaction(function () use ($user, $runId, $lease): FileSearchClaim {
            [$run, $preparation, $control, $now, $policy] = $this->locked($user, $runId, $lease);
            if ($control->getAttribute('busy_token') !== null || $preparation->getAttribute('lease_token') !== null) {
                throw new FileSearchCoordinationException('permit_occupied');
            }
            $fingerprint = $this->fingerprint($run, $preparation);
            $intents = $preparation->operations()->whereNull('intent_id')->lockForUpdate()->get();
            if ($intents->count() > 1) {
                throw new FileSearchCoordinationException('intent_conflict');
            }
            $intent = $intents->first();
            if ($intent !== null && ($intent->kind->value !== 'create_store'
                || $intent->getAttribute('request_fingerprint') !== $fingerprint
                || $intent->observations()->exists())) {
                throw new FileSearchCoordinationException('intent_not_reusable');
            }
            $this->capacity($control, $runId, $now, $policy, $intent === null ? 1 : 0);
            if ($intent === null) {
                $intent = new FileSearchOperation;
                $intent->forceFill([
                    'run_id' => $runId, 'event_key' => (string) Str::uuid(), 'subject_key' => 'store',
                    'kind' => 'create_store', 'state' => 'prepared', 'request_fingerprint' => $fingerprint, 'created_at' => $now,
                ])->save();
            }
            $token = (string) Str::uuid();
            $expires = $now->addSeconds(FileSearchTrial::leaseSeconds())->min($preparation->getAttribute('requested_at')->addSeconds($policy['preparation_window_seconds']));
            $preparation->forceFill([
                'lease_token' => $token, 'lease_expires_at' => $expires, 'preparation_status' => 'preparing',
                'next_action_at' => $preparation->getAttribute('next_action_at')->max($expires), 'updated_at' => $now,
            ])->save();
            $control->forceFill([
                'busy_run_id' => $runId, 'busy_intent_id' => $intent->id, 'busy_token' => $token,
                'busy_since' => $now, 'updated_at' => $now,
            ])->save();

            $claim = new FileSearchClaim($runId, $intent->id, $token);
            $this->owned($user, $claim, $lease, admission: false);

            return $claim;
        });
    }

    public function verify(#[\SensitiveParameter] User $user, #[\SensitiveParameter] FileSearchClaim $claim, #[\SensitiveParameter] FileSearchProviderLease $lease): void
    {
        $this->transaction(function () use ($user, $claim, $lease): void {
            $this->owned($user, $claim, $lease, admission: false);
        });
    }

    /** The barrier is committed before the caller may invoke the testing-only gateway. */
    public function recordDispatchBarrier(#[\SensitiveParameter] User $user, #[\SensitiveParameter] FileSearchClaim $claim, #[\SensitiveParameter] FileSearchProviderLease $lease, bool $authorized = false, bool $simulation = false): void
    {
        FileSearchTrial::entry($claim->runId);
        if ($simulation) {
            FileSearchSimulation::assertEnabled();
        }
        if (! $authorized || (! app(FileSearchTrial::class)->signed() && (! app()->environment('testing') || (! $simulation && config('file_search.allow_real') !== false)))) {
            throw new FileSearchCoordinationException('dispatch_not_authorized');
        }
        $this->transaction(function () use ($user, $claim, $lease): void {
            [$run, $preparation, $control, $intent, $now, $policy] = $this->owned($user, $claim, $lease);
            if ($intent->observations()->exists()) {
                throw new FileSearchCoordinationException('already_dispatched');
            }
            $this->capacity($control, $run->id, $now, $policy, 0);
            (new FileSearchOperation)->forceFill([
                'run_id' => $run->id, 'intent_id' => $intent->id, 'event_key' => (string) Str::uuid(),
                'subject_key' => 'store', 'kind' => 'create_store', 'state' => 'dispatched', 'created_at' => $now,
            ])->save();
            $control->forceFill(['next_request_at' => $now->addSeconds($policy['min_request_interval_seconds']), 'updated_at' => $now])->save();
            $this->owned($user, $claim, $lease, admission: false);
        });
    }

    /** Confirm only under a fresh lease. No HTTP or retries occur in this transaction. */
    public function resolve(#[\SensitiveParameter] User $user, #[\SensitiveParameter] FileSearchClaim $claim, #[\SensitiveParameter] FileSearchProviderLease $lease, #[\SensitiveParameter] ?RemoteStore $store, #[\SensitiveParameter] ?FileSearchException $failure = null): void
    {
        $this->transaction(function () use ($user, $claim, $lease, $store, $failure): void {
            [, $preparation, $control, $intent, $now] = $this->owned($user, $claim, $lease, admission: false);
            if ($intent->observations()->orderByDesc('id')->first()?->state !== FileSearchOperationState::Dispatched
                || (($store === null) === ($failure === null)) || ($store !== null && ! ResourceNames::store($store->name))) {
                throw new FileSearchCoordinationException('invalid_result');
            }
            $state = $store !== null ? 'confirmed' : ($failure->outcomeUncertain ? 'uncertain' : 'rejected');
            $error = $failure === null ? null : 'store_'.$failure->failure->value;
            if ($store !== null) {
                $preparation->forceFill(['remote_store_name' => $store->name, 'updated_at' => $now])->save();
            } else {
                if ($failure === null) {
                    throw new FileSearchCoordinationException('invalid_result');
                }
                $preparation->forceFill(['preparation_status' => 'needs_review', 'error_code' => $error, 'updated_at' => $now])->save();
                $this->pause($control, $now, $failure);
            }
            $this->observe($intent, $state, $now, $error, $store?->name, $failure?->httpStatus);
            // Events, a delayed transaction or a revoked token must roll back the result too.
            $currentPreparation = $preparation->fresh();
            $currentControl = $control->fresh();
            if ($currentPreparation === null || $currentControl === null || ! $claim->owns($currentPreparation, $currentControl)
                || $currentPreparation->getAttribute('lease_expires_at')->lte($this->clock())) {
                throw new FileSearchCoordinationException('stale_claim');
            }
            $expires = $currentPreparation->getAttribute('lease_expires_at');
            $this->clearPermit($preparation, $control, $now, next: null);
            $this->locks->assertHeld($preparation->getAttribute('provider_project_key'), $lease);
            if ($expires->lte($this->clock())) {
                throw new FileSearchCoordinationException('stale_claim');
            }
        });
    }

    /**
     * Recovery authority is strictly conservative. An expired matching token may
     * preserve evidence and block progress, never confirm a store or send again.
     */
    public function quarantine(#[\SensitiveParameter] User $user, #[\SensitiveParameter] FileSearchClaim $claim, #[\SensitiveParameter] FileSearchProviderLease $lease, #[\SensitiveParameter] ?RemoteStore $received = null): void
    {
        $this->transaction(function () use ($user, $claim, $lease, $received): void {
            [, $preparation, $control, $now] = $this->locked($user, $claim->runId, $lease, admission: false, recovery: true);
            $intent = FileSearchOperation::query()->whereKey($claim->intentId)->lockForUpdate()->firstOrFail();
            if (! $claim->owns($preparation, $control) || $intent->run_id !== $claim->runId || $intent->intent_id !== null
                || $intent->kind->value !== 'create_store' || $intent->state !== FileSearchOperationState::Prepared
                || $intent->getAttribute('request_fingerprint') !== $this->fingerprint($preparation->run, $preparation)
                || ($received !== null && ! ResourceNames::store($received->name))) {
                throw new FileSearchCoordinationException('stale_claim');
            }
            $latest = $intent->observations()->orderByDesc('id')->first();
            if (! in_array($latest?->state, [FileSearchOperationState::Dispatched, FileSearchOperationState::AwaitingRemote], true)) {
                throw new FileSearchCoordinationException('outcome_not_quarantinable');
            }
            $this->observe($intent, 'uncertain', $now, 'store_outcome_unknown', evidence: $received?->name);
            $preparation->forceFill(['preparation_status' => 'needs_review', 'error_code' => 'store_outcome_unknown', 'next_action_at' => null, 'updated_at' => $now])->save();
            $control->forceFill(['pause_code' => 'store_uncertain', 'paused_until' => null, 'updated_at' => $now])->save();
            // Keep the permit/lease as evidence; explicit recovery may retire it.
            $currentPreparation = $preparation->fresh();
            $currentControl = $control->fresh();
            if ($currentPreparation === null || $currentControl === null || ! $claim->owns($currentPreparation, $currentControl)) {
                throw new FileSearchCoordinationException('stale_claim');
            }
            $this->locks->assertHeld($preparation->getAttribute('provider_project_key'), $lease);
        });
    }

    /** Inspect an abandoned permit under physical exclusion; expiry alone grants no send. */
    public function recoverAbandoned(#[\SensitiveParameter] User $user, int $runId, #[\SensitiveParameter] FileSearchProviderLease $lease): bool
    {
        if (app(FileSearchTrial::class)->signed()) {
            FileSearchTrial::entry($runId);
        }

        return $this->transaction(function () use ($user, $runId, $lease): bool {
            [, $preparation, $control, $now] = $this->locked($user, $runId, $lease, admission: false, recovery: true);
            if ($preparation->remote_store_name !== null) {
                return false;
            }
            if ($preparation->getAttribute('lease_token') === null) {
                if ($control->getAttribute('busy_token') === null && $preparation->preparation_status === FileSearchPreparationStatus::Preparing) {
                    $roots = $preparation->operations()->whereNull('intent_id')->lockForUpdate()->get();
                    $root = $roots->first();
                    if ($roots->count() === 1 && $root !== null && $root->kind->value === 'create_store'
                        && $root->getAttribute('request_fingerprint') === $this->fingerprint($preparation->run, $preparation)) {
                        $latest = $root->observations()->orderByDesc('id')->first();
                        if (in_array($latest?->state, [FileSearchOperationState::Dispatched, FileSearchOperationState::AwaitingRemote], true)) {
                            $this->observe($root, 'uncertain', $now, 'store_outcome_unknown');
                            $preparation->forceFill(['preparation_status' => 'needs_review', 'error_code' => 'store_outcome_unknown', 'next_action_at' => null, 'updated_at' => $now])->save();
                            $control->forceFill(['pause_code' => 'store_uncertain', 'paused_until' => null, 'updated_at' => $now])->save();
                            $this->locks->assertHeld($preparation->getAttribute('provider_project_key'), $lease);

                            return false;
                        }
                    }
                }

                return $control->getAttribute('busy_token') === null
                    && in_array($preparation->preparation_status, [FileSearchPreparationStatus::Pending, FileSearchPreparationStatus::Preparing], true)
                    && $preparation->getAttribute('next_action_at') !== null;
            }
            if ($preparation->getAttribute('lease_expires_at')->gt($now) || $control->getAttribute('busy_run_id') !== $runId) {
                return false;
            }
            $intent = FileSearchOperation::query()->whereKey($control->getAttribute('busy_intent_id'))->lockForUpdate()->firstOrFail();
            $claim = new FileSearchClaim($runId, $intent->id, $preparation->getAttribute('lease_token'));
            if (! $claim->owns($preparation, $control) || $intent->intent_id !== null || $intent->kind->value !== 'create_store'
                || $intent->getAttribute('request_fingerprint') !== $this->fingerprint($preparation->run, $preparation)) {
                throw new FileSearchCoordinationException('stale_claim');
            }
            $latest = $intent->observations()->orderByDesc('id')->first();
            if (in_array($latest?->state, [FileSearchOperationState::Dispatched, FileSearchOperationState::AwaitingRemote], true)) {
                $this->observe($intent, 'uncertain', $now, 'store_outcome_unknown');
            } elseif ($latest !== null && $latest->state !== FileSearchOperationState::Uncertain) {
                return false;
            }
            if ($latest !== null) {
                $preparation->forceFill(['preparation_status' => 'needs_review', 'error_code' => 'store_outcome_unknown', 'updated_at' => $now])->save();
                $control->forceFill(['pause_code' => 'store_uncertain', 'paused_until' => null, 'updated_at' => $now])->save();
            }
            $next = $latest === null ? $preparation->getAttribute('next_action_at') : null;
            $this->clearPermit($preparation, $control, $now, $next);
            $this->locks->assertHeld($preparation->getAttribute('provider_project_key'), $lease);

            return $latest === null && $next !== null && $preparation->preparation_status === FileSearchPreparationStatus::Preparing;
        });
    }

    private function clearPermit(#[\SensitiveParameter] RunFileSearch $preparation, #[\SensitiveParameter] FileSearchProviderControl $control, CarbonImmutable $now, ?CarbonImmutable $next): void
    {
        if ($preparation->remote_store_name !== null && $preparation->cleanup_status->value === 'not_requested') {
            $next = $this->documentContinuationAt($preparation, $control, $next);
        }
        $control->forceFill(['busy_run_id' => null, 'busy_intent_id' => null, 'busy_token' => null, 'busy_since' => null, 'updated_at' => $now])->save();
        $preparation->forceFill(['lease_token' => null, 'lease_expires_at' => null, 'next_action_at' => $next, 'updated_at' => $now])->save();
    }

    public function scheduleRecovery(#[\SensitiveParameter] User $user, int $runId, #[\SensitiveParameter] FileSearchProviderLease $lease, bool $rearm): bool
    {
        return $this->transaction(function () use ($user, $runId, $lease, $rearm): bool {
            [, $preparation, $control, $now, $policy] = $this->locked($user, $runId, $lease, recovery: true);
            if ($preparation->remote_store_name !== null || $preparation->preparation_status === FileSearchPreparationStatus::NeedsReview
                || $control->getAttribute('busy_token') !== null || $preparation->getAttribute('lease_token') !== null) {
                return false;
            }
            $next = $preparation->getAttribute('next_action_at');
            if ($next === null && (! $rearm || ! LocalPreparationWork::pristine($preparation))) {
                return false;
            }
            if ($next?->gt($now)) {
                return false;
            }
            $roots = $preparation->operations()->whereNull('intent_id')->lockForUpdate()->get();
            if ($roots->count() > 1 || ($roots->first() !== null && ($roots->first()->kind->value !== 'create_store' || $roots->first()->observations()->exists()))) {
                return false;
            }
            $this->capacity($control, $runId, $now, $policy, $roots->isEmpty() ? 1 : 0);
            $preparation->forceFill(['next_action_at' => $now->addSeconds(LocalPreparationWork::RECOVERY_DELAY_SECONDS), 'updated_at' => $now])->save();
            $this->locks->assertHeld($preparation->getAttribute('provider_project_key'), $lease);

            return true;
        });
    }

    private function observe(#[\SensitiveParameter] FileSearchOperation $intent, string $state, CarbonImmutable $now, ?string $error = null, #[\SensitiveParameter] ?string $store = null, ?int $http = null, #[\SensitiveParameter] ?string $evidence = null): void
    {
        (new FileSearchOperation)->forceFill([
            'run_id' => $intent->run_id, 'intent_id' => $intent->id, 'event_key' => (string) Str::uuid(),
            'subject_key' => 'store', 'kind' => 'create_store', 'state' => $state, 'created_at' => $now,
            'error_code' => $error, 'remote_store_name' => $store, 'remote_resource_name' => $store,
            'http_status' => $http, 'received_store_evidence' => $evidence,
        ])->save();
    }

    private function pause(#[\SensitiveParameter] FileSearchProviderControl $control, CarbonImmutable $now, #[\SensitiveParameter] FileSearchException $failure): void
    {
        // Never downgrade an indefinite pause to a timed pause or silently clear one.
        if ($failure->outcomeUncertain) {
            $control->forceFill(['pause_code' => 'store_uncertain', 'paused_until' => null, 'updated_at' => $now])->save();
        } elseif ($control->getAttribute('pause_code') === null && in_array($failure->failure, [FileSearchFailure::Quota, FileSearchFailure::Authentication], true)) {
            $until = $failure->failure === FileSearchFailure::Quota && $failure->retryAfterSeconds !== null ? $now->addSeconds($failure->retryAfterSeconds) : null;
            $control->forceFill(['pause_code' => $failure->failure === FileSearchFailure::Quota ? 'provider_quota' : 'provider_authentication', 'paused_until' => $until, 'updated_at' => $now])->save();
        }
    }

    /** Release only an unsubmitted reservation. Dispatched/unresolved ownership is preserved. */
    public function release(#[\SensitiveParameter] User $user, #[\SensitiveParameter] FileSearchClaim $claim, #[\SensitiveParameter] FileSearchProviderLease $lease): void
    {
        $this->transaction(function () use ($user, $claim, $lease): void {
            [, $preparation, $control, $intent, $now] = $this->owned($user, $claim, $lease, admission: false);
            if ($intent->observations()->exists()) {
                throw new FileSearchCoordinationException('outcome_unresolved');
            }
            $expires = $preparation->getAttribute('lease_expires_at');
            // Restrictive compound FK references the run's token: clear the child first.
            $control->forceFill(['busy_run_id' => null, 'busy_intent_id' => null, 'busy_token' => null, 'busy_since' => null, 'updated_at' => $now])->save();
            $preparation->forceFill(['lease_token' => null, 'lease_expires_at' => null, 'updated_at' => $now])->save();
            $this->locks->assertHeld($preparation->getAttribute('provider_project_key'), $lease);
            if ($expires->lte($this->clock())) {
                throw new FileSearchCoordinationException('stale_claim');
            }
        });
    }

    /** @return array{AnalysisRun, RunFileSearch, FileSearchProviderControl, CarbonImmutable, array<string, int|null>} */
    private function locked(#[\SensitiveParameter] User $user, int $runId, #[\SensitiveParameter] FileSearchProviderLease $lease, bool $admission = true, bool $recovery = false, bool $documents = false, bool $verification = false): array
    {
        if (FileSearchTrial::requested() || FileSearchTrial::artifactExists()) {
            app(FileSearchTrial::class)->identity($runId);
        }
        $reference = AnalysisRun::query()->findOrFail($runId);
        // Fail before SQL row locks if the caller does not own the physical scope.
        Gate::forUser($user)->authorize('view', $reference);
        $this->locks->assertHeld((string) config('file_search.provider_project_key'), $lease);
        Project::query()->whereKey($reference->project_id)->lockForUpdate()->firstOrFail();
        $run = AnalysisRun::query()->whereKey($runId)->lockForUpdate()->firstOrFail();
        Gate::forUser($user)->authorize('create', [RunFileSearch::class, $run]);
        LocalPreparationWork::configuration($run);
        $preparation = RunFileSearch::query()->whereKey($runId)->lockForUpdate()->firstOrFail();
        if (OperationalPolicy::validate($preparation->execution_policy_snapshot) === FileSearchTrial::policy()) {
            app(FileSearchTrial::class)->identity($runId);
        }
        $key = $preparation->getAttribute('provider_project_key');
        $this->locks->assertHeld($key ?? '', $lease);
        $control = FileSearchProviderControl::query()->where('provider_project_key', $key)->lockForUpdate()->firstOrFail();
        $now = $this->clock();
        $policy = OperationalPolicy::configured(config('file_search.provider_project_key'), config('file_search.operational_policy'));
        if ($key !== config('file_search.provider_project_key') || $preparation->getAttribute('requested_by_user_id') !== $user->id
            || $preparation->getAttribute('requested_at') === null || (! $recovery && $preparation->getAttribute('next_action_at') === null)
            || OperationalPolicy::validate($preparation->execution_policy_snapshot) !== $policy
            || OperationalPolicy::validate($control->policy_snapshot) !== $policy) {
            throw new FileSearchCoordinationException('configuration');
        }
        $statuses = $documents ? [FileSearchPreparationStatus::Preparing, FileSearchPreparationStatus::Indexing, FileSearchPreparationStatus::NeedsReview]
            : ($recovery ? [FileSearchPreparationStatus::Pending, FileSearchPreparationStatus::Preparing, FileSearchPreparationStatus::NeedsReview] : [FileSearchPreparationStatus::Pending, FileSearchPreparationStatus::Preparing]);
        if (! in_array($preparation->preparation_status, $statuses, true)
            || $preparation->cleanup_status !== FileSearchCleanupStatus::NotRequested || (! $documents && ! $recovery && $preparation->remote_store_name !== null)
            || ($documents && ($preparation->remote_store_name === null || ! $preparation->operations()->where('kind', 'create_store')->where('state', 'confirmed')->where('remote_store_name', $preparation->remote_store_name)->exists()))
            || (! $verification && $preparation->getRawOriginal('verification_checkpoint') !== null)
            || $preparation->documents()->count() < 5 || $preparation->documents()->count() !== $run->runDocuments()->count()
            || (! $documents && $preparation->documents()->where('status', '!=', 'pending')->exists())
            || $run->runDocuments()->sum('size_snapshot') > $policy['max_input_bytes']) {
            throw new FileSearchCoordinationException('ineligible');
        }
        if ($admission) {
            if ($control->getAttribute('pause_code') === 'provider_quota' && $control->getAttribute('paused_until')?->lte($now)) {
                $control->forceFill(['pause_code' => null, 'paused_until' => null, 'updated_at' => $now])->save();
            }
            if ($control->getAttribute('pause_code') !== null) {
                throw new FileSearchCoordinationException('provider_paused');
            }
            if ($control->getAttribute('next_request_at')?->gt($now)) {
                throw new FileSearchCoordinationException('rate_limited');
            }
            if ($preparation->getAttribute('requested_at')->addSeconds($policy['preparation_window_seconds'])->lte($now)) {
                throw new FileSearchCoordinationException('preparation_expired');
            }
        }

        return [$run, $preparation, $control, $now, $policy];
    }

    /** @return array{AnalysisRun, RunFileSearch, FileSearchProviderControl, FileSearchOperation, CarbonImmutable, array<string, int|null>} */
    private function owned(#[\SensitiveParameter] User $user, #[\SensitiveParameter] FileSearchClaim $claim, #[\SensitiveParameter] FileSearchProviderLease $lease, bool $admission = true): array
    {
        [$run, $preparation, $control, $now, $policy] = $this->locked($user, $claim->runId, $lease, $admission);
        $intent = FileSearchOperation::query()->whereKey($claim->intentId)->lockForUpdate()->firstOrFail();
        $now = $this->clock();
        if (! $claim->owns($preparation, $control) || $preparation->getAttribute('lease_expires_at') === null
            || $preparation->getAttribute('lease_expires_at')->lte($now)
            || $intent->run_id !== $run->id || $intent->intent_id !== null || $intent->kind->value !== 'create_store'
            || $intent->state !== FileSearchOperationState::Prepared
            || $intent->getAttribute('request_fingerprint') !== $this->fingerprint($run, $preparation)) {
            throw new FileSearchCoordinationException('stale_claim');
        }

        return [$run, $preparation, $control, $intent, $now, $policy];
    }

    private function fingerprint(#[\SensitiveParameter] AnalysisRun $run, #[\SensitiveParameter] RunFileSearch $preparation): string
    {
        $configuration = AnalysisConfiguration::validate($run->configuration_snapshot);

        return hash('sha256', json_encode([
            'version' => 1, 'kind' => 'create_store', 'run_id' => $run->id,
            'provider' => $preparation->getAttribute('provider_project_key'), 'display_name' => 'soa-'.$preparation->correlation_key,
            'indexing_profile' => $configuration['indexing_profile'],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    /** @param array<string, int|null> $policy */
    private function capacity(#[\SensitiveParameter] FileSearchProviderControl $control, int $runId, CarbonImmutable $now, #[\SensitiveParameter] array $policy, int $additional, bool $diagnostic = false, bool $cleanup = false): void
    {
        // Count roots, never observations. Unresolved reservations never age out.
        $roots = DB::table('file_search_operations as root')->join('run_file_search as prep', 'prep.run_id', '=', 'root.run_id')
            ->leftJoin('file_search_operations as observation', 'observation.intent_id', '=', 'root.id')
            ->where('prep.provider_project_key', $control->getKey())->whereNull('root.intent_id')
            ->groupBy('root.id', 'root.run_id')->select(['root.id', 'root.run_id'])
            ->selectRaw("MAX(CASE WHEN observation.state = 'dispatched' THEN 1 ELSE 0 END) AS crossed")
            ->selectRaw("MAX(CASE WHEN observation.state IN ('confirmed','rejected') THEN observation.created_at END) AS closed_at")->get();
        $windowUsed = 0;
        $preparationUsed = 0;
        foreach ($roots as $root) {
            $crossed = (int) $root->crossed === 1;
            $open = $root->closed_at === null;
            if ($open || ($crossed && CarbonImmutable::parse($root->closed_at)->gt($now->subSeconds($policy['request_window_seconds'])))) {
                $windowUsed++;
            }
            if ((int) $root->run_id === $runId && ($open || $crossed)) {
                $preparationUsed++;
            }
        }
        if ($cleanup) {
            if ($windowUsed + $additional > $policy['max_requests_per_window']) {
                throw new FileSearchCoordinationException('cleanup_shared_capacity_exhausted');
            }

            return;
        }
        if ($diagnostic && $preparationUsed + $additional > $policy['max_requests_per_preparation']) {
            throw new FileSearchCoordinationException('verification_requests_exhausted');
        }
        if ($diagnostic && $windowUsed + $additional > $policy['max_requests_per_window'] - $policy['cleanup_request_reserve']) {
            throw new FileSearchCoordinationException('verification_shared_capacity_exhausted');
        }
        if ($windowUsed + $additional > $policy['max_requests_per_window'] - $policy['cleanup_request_reserve']
            || $preparationUsed + $additional > $policy['max_requests_per_preparation']) {
            if (FileSearchTrial::requested()) {
                app(FileSearchTrial::class)->stopPreparation($runId);
            }
            throw new FileSearchCoordinationException('capacity');
        }
    }

    /** @template T
     * @param  callable(): T  $operation
     * @return T
     */
    private function transaction(#[\SensitiveParameter] callable $operation): mixed
    {
        if (DB::transactionLevel() !== 0) {
            throw new FileSearchCoordinationException('independent_transaction_required');
        }
        try {
            return DB::transaction(function () use ($operation): mixed {
                DB::statement("SET LOCAL lock_timeout = '500ms'");
                DB::statement("SET LOCAL statement_timeout = '5s'");

                return $operation();
            });
        } catch (FileSearchCoordinationException $exception) {
            throw $exception;
        } catch (AuthorizationException) {
            throw new FileSearchCoordinationException('not_authorized');
        } catch (Throwable) {
            // Do not chain SQL bindings, model attributes, policies or ownership tokens.
            throw new FileSearchCoordinationException('transaction_failed');
        }
    }

    private function clock(): CarbonImmutable
    {
        if (FileSearchSimulation::documentsRequested()) {
            return app(FileSearchDocumentClock::class)->now();
        }

        return CarbonImmutable::parse(DB::selectOne('select clock_timestamp() as instant')->instant);
    }
}
