<?php

namespace App\Models;

use App\Casts\ProtectedVerificationCheckpoint;
use App\Enums\AnalysisRunStatus;
use App\Enums\FileSearchCleanupStatus;
use App\Enums\FileSearchPreparationStatus;
use App\Services\Analysis\AnalysisConfiguration;
use App\Services\FileSearch\OperationalPolicy;
use App\Services\FileSearch\VerificationCheckpoint;
use Illuminate\Database\Eloquent\Attributes\Guarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * @property int $run_id
 * @property string $correlation_key
 * @property FileSearchPreparationStatus $preparation_status
 * @property FileSearchCleanupStatus $cleanup_status
 * @property string|null $remote_store_name
 * @property array<string, int|null>|null $execution_policy_snapshot
 * @property-read FileSearchProviderControl|null $providerControl
 * @property-read User|null $requester
 * @property-read AnalysisRun $run
 */
#[Guarded(['*'])]
class RunFileSearch extends Model
{
    protected $table = 'run_file_search';

    protected $primaryKey = 'run_id';

    public $incrementing = false;

    protected $dateFormat = 'Y-m-d H:i:s.uP';

    protected $attributes = ['preparation_status' => 'pending', 'cleanup_status' => 'not_requested'];

    protected $visible = ['run_id', 'preparation_status', 'cleanup_status', 'ready_at', 'cleaned_at', 'created_at', 'updated_at'];

    protected function casts(): array
    {
        return [
            'preparation_status' => FileSearchPreparationStatus::class,
            'cleanup_status' => FileSearchCleanupStatus::class,
            'ready_at' => 'immutable_datetime', 'cleaned_at' => 'immutable_datetime',
            'requested_at' => 'immutable_datetime', 'next_action_at' => 'immutable_datetime',
            'lease_expires_at' => 'immutable_datetime', 'execution_policy_snapshot' => 'array',
            'verification_checkpoint' => ProtectedVerificationCheckpoint::class,
        ];
    }

    protected static function booted(): void
    {
        static::saving(fn (self $preparation) => $preparation->validateOperationalAttributes());
        static::creating(function (self $preparation): void {
            $run = $preparation->run()->firstOrFail();
            $configuration = AnalysisConfiguration::validate($run->configuration_snapshot);
            if ($configuration['schema_version'] !== 2 || $run->status !== AnalysisRunStatus::Queued
                || $preparation->preparation_status !== FileSearchPreparationStatus::Pending
                || $preparation->cleanup_status !== FileSearchCleanupStatus::NotRequested
                || $preparation->remote_store_name !== null) {
                throw new LogicException('Only a pending local preparation for a queued v2 run can be created.');
            }
        });
        static::updating(function (self $preparation): void {
            if ($preparation->isDirty(['run_id', 'correlation_key', 'created_at'])
                || ($preparation->isDirty('remote_store_name') && $preparation->getRawOriginal('remote_store_name') !== null)) {
                throw new LogicException('File Search preparation identity is immutable.');
            }
            foreach (['ready_at', 'cleaned_at'] as $field) {
                if ($preparation->isDirty($field) && $preparation->getRawOriginal($field) !== null) {
                    throw new LogicException('Confirmed File Search dates are immutable.');
                }
            }
            if ($preparation->isDirty('preparation_status') && ! FileSearchPreparationStatus::from($preparation->getRawOriginal('preparation_status'))->canTransitionTo($preparation->preparation_status)) {
                throw new LogicException('Invalid File Search preparation transition.');
            }
            if ($preparation->isDirty('cleanup_status') && ! FileSearchCleanupStatus::from($preparation->getRawOriginal('cleanup_status'))->canTransitionTo($preparation->cleanup_status)) {
                throw new LogicException('Invalid File Search cleanup transition.');
            }
            if ($preparation->isDirty('preparation_status') && $preparation->preparation_status === FileSearchPreparationStatus::Ready) {
                VerificationCheckpoint::assertEvidence($preparation, complete: true);
                $selected = $preparation->run->runDocuments()->count();
                if ($selected < 5 || $preparation->documents()->count() !== $selected
                    || $preparation->run()->firstOrFail()->status !== AnalysisRunStatus::Queued
                    || $preparation->run()->firstOrFail()->started_at !== null
                    || $preparation->getAttribute('error_code') !== null
                    || $preparation->documents()->whereNotNull('error_code')->exists()
                    || $preparation->providerControl?->getAttribute('pause_code') !== null
                    || $preparation->documents()->where('status', '!=', 'active')->exists()
                    || $preparation->cleanup_status !== FileSearchCleanupStatus::NotRequested
                    || $preparation->operations()->where('state', 'prepared')->whereDoesntHave('observations', fn ($query) => $query->whereIn('state', ['confirmed', 'rejected']))->exists()) {
                    throw new LogicException('Readiness requires the entire selection active and no unresolved intents.');
                }
            }
        });
        static::deleting(fn () => throw new LogicException('File Search preparation history cannot be deleted.'));
    }

    private function validateOperationalAttributes(): void
    {
        $identity = ['provider_project_key', 'requested_by_user_id', 'requested_at', 'execution_policy_snapshot'];
        foreach ($identity as $field) {
            if ($this->exists && $this->isDirty($field) && $this->getRawOriginal($field) !== null) {
                throw new LogicException('File Search operational request is immutable.');
            }
        }
        $present = count(array_filter($identity, fn ($key) => $this->getAttribute($key) !== null));
        if (! in_array($present, [0, 4], true)
            || (($this->getAttribute('lease_token') === null) !== ($this->getAttribute('lease_expires_at') === null))) {
            throw new LogicException('Incomplete File Search operational request or lease.');
        }
        if ($present === 0) {
            foreach (['next_action_at', 'lease_token', 'lease_expires_at', 'verification_checkpoint'] as $field) {
                if ($this->getAttribute($field) !== null) {
                    throw new LogicException('File Search operational metadata requires a request.');
                }
            }

            return;
        }
        $run = $this->run()->firstOrFail();
        $configuration = AnalysisConfiguration::validate($run->configuration_snapshot);
        if (! OperationalPolicy::validProjectKey($this->getAttribute('provider_project_key'))
            || $configuration['schema_version'] !== 2 || ($configuration['indexing_enabled'] ?? false) !== true
            || $this->getAttribute('requested_by_user_id') !== $run->project->user_id
            || ((! $this->exists || $this->getRawOriginal('requested_at') === null) && $run->status !== AnalysisRunStatus::Queued)) {
            throw new LogicException('Invalid File Search operational request binding.');
        }
        $this->execution_policy_snapshot = OperationalPolicy::validate($this->getAttribute('execution_policy_snapshot'));
        $checkpoint = $this->getAttribute('verification_checkpoint');
        if ($checkpoint !== null) {
            $ids = $run->runDocuments()->pluck('id')->all();
            if ($checkpoint['next_position'] > count($ids) + 1
                || array_diff($checkpoint['seen_run_document_ids'], $ids) !== []
                || $checkpoint['page_count'] > $this->execution_policy_snapshot['max_pages_per_verification']) {
                throw new LogicException('Invalid File Search verification binding.');
            }
        }
    }

    /** @return BelongsTo<FileSearchProviderControl, $this> */
    public function providerControl(): BelongsTo
    {
        return $this->belongsTo(FileSearchProviderControl::class, 'provider_project_key', 'provider_project_key');
    }

    /** @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by_user_id');
    }

    /** @return BelongsTo<AnalysisRun, $this> */
    public function run(): BelongsTo
    {
        return $this->belongsTo(AnalysisRun::class, 'run_id');
    }

    /** @return HasMany<RunFileSearchDocument, $this> */
    public function documents(): HasMany
    {
        return $this->hasMany(RunFileSearchDocument::class, 'run_id', 'run_id');
    }

    /** @return HasMany<FileSearchOperation, $this> */
    public function operations(): HasMany
    {
        return $this->hasMany(FileSearchOperation::class, 'run_id', 'run_id')->orderBy('id');
    }
}
