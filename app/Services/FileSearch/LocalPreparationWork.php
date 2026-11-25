<?php

namespace App\Services\FileSearch;

use App\Enums\FileSearchCleanupStatus;
use App\Enums\FileSearchPreparationStatus;
use App\Jobs\AdvanceFileSearchPreparation;
use App\Models\AnalysisRun;
use App\Models\Project;
use App\Models\RunFileSearch;
use App\Services\Analysis\AnalysisConfiguration;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use LogicException;

final class LocalPreparationWork
{
    // Local queue recovery throttle, unrelated to provider pacing or quotas.
    public const RECOVERY_DELAY_SECONDS = 300;

    public static function configuration(#[\SensitiveParameter] AnalysisRun $run): void
    {
        $configuration = AnalysisConfiguration::validate($run->configuration_snapshot);
        if ($configuration['schema_version'] !== 2 || ($configuration['indexing_enabled'] ?? false) !== true) {
            throw new LogicException('File Search requires explicit v2 indexing permission.');
        }
    }

    public static function pristine(#[\SensitiveParameter] RunFileSearch $preparation): bool
    {
        return $preparation->preparation_status === FileSearchPreparationStatus::Pending
            && $preparation->cleanup_status === FileSearchCleanupStatus::NotRequested
            && $preparation->remote_store_name === null
            && $preparation->getAttribute('lease_token') === null
            && $preparation->getRawOriginal('verification_checkpoint') === null
            && ! $preparation->operations()->exists()
            && ! $preparation->documents()->where(function ($query) {
                $query->where('status', '!=', 'pending')->orWhereNotNull('remote_store_name')
                    ->orWhereNotNull('remote_document_name')->orWhereNotNull('remote_operation_name');
            })->exists();
    }

    public static function dispatch(int $runId, ?DateTimeInterface $due = null): void
    {
        $due = $due === null ? null : self::queueAvailableAt($due);
        // DB callback also makes Bus::fake observe the real commit boundary.
        DB::afterCommit(static fn () => Bus::dispatch((new AdvanceFileSearchPreparation($runId))->delay($due)->afterCommit()));
    }

    /** DatabaseQueue persists integer seconds; never make a precise eligibility date earlier. */
    public static function queueAvailableAt(DateTimeInterface $due): CarbonImmutable
    {
        return CarbonImmutable::instance($due)->ceilSecond();
    }

    /** Return true only when a due local scheduling request was recovered/acknowledged. */
    public function handle(int $runId, bool $recover = false): bool
    {
        FileSearchTrial::entry($runId);
        $run = AnalysisRun::query()->find($runId);
        if ($run === null) {
            return false;
        }

        return DB::transaction(function () use ($run, $recover): bool {
            Project::query()->whereKey($run->project_id)->lockForUpdate()->firstOrFail();
            $current = AnalysisRun::query()->whereKey($run->id)->lockForUpdate()->firstOrFail();
            $preparation = RunFileSearch::query()->whereKey($run->id)->lockForUpdate()->first();
            if ($preparation === null || $preparation->getAttribute('requested_at') === null
                || $preparation->getAttribute('next_action_at') === null || ! self::pristine($preparation)) {
                return false;
            }
            $owner = $current->project->user;
            if ($preparation->getAttribute('requested_by_user_id') !== $owner->id
                || Gate::forUser($owner)->denies('create', [RunFileSearch::class, $current])) {
                return false;
            }
            try {
                self::configuration($current);
                $policy = OperationalPolicy::configured(config('file_search.provider_project_key'), config('file_search.operational_policy'));
                if ($preparation->getAttribute('provider_project_key') !== config('file_search.provider_project_key')
                    || OperationalPolicy::validate($preparation->execution_policy_snapshot) !== $policy
                    || $preparation->providerControl === null
                    || OperationalPolicy::validate($preparation->providerControl->policy_snapshot) !== $policy) {
                    return false;
                }
            } catch (LogicException) {
                return false;
            }
            if ($preparation->documents()->count() < 5
                || $preparation->documents()->count() !== $current->runDocuments()->count()
                || $preparation->providerControl->getAttribute('pause_code') !== null
                || $preparation->providerControl->getAttribute('busy_token') !== null) {
                return false;
            }
            if ($recover && $preparation->getAttribute('next_action_at')->isFuture()) {
                return false;
            }
            $preparation->setAttribute('next_action_at', $recover ? now()->addSeconds(self::RECOVERY_DELAY_SECONDS) : null);
            $preparation->save();
            if ($recover) {
                self::dispatch($current->id);
            }

            // C2 acknowledges local delivery only. C3 must explicitly implement remote coordination.
            return true;
        });
    }
}
