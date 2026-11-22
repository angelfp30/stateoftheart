<?php

namespace App\Models;

use App\Enums\AnalysisRunStatus;
use App\Enums\FileSearchCleanupStatus;
use App\Enums\FileSearchPreparationStatus;
use App\Services\Analysis\AnalysisConfiguration;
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
        ];
    }

    protected static function booted(): void
    {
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
                $selected = $preparation->run->runDocuments()->count();
                if ($selected < 5 || $preparation->documents()->count() !== $selected
                    || $preparation->documents()->where('status', '!=', 'active')->exists()
                    || $preparation->cleanup_status !== FileSearchCleanupStatus::NotRequested
                    || $preparation->operations()->where('state', 'prepared')->whereDoesntHave('observations', fn ($query) => $query->whereIn('state', ['confirmed', 'rejected']))->exists()) {
                    throw new LogicException('Readiness requires the entire selection active and no unresolved intents.');
                }
            }
        });
        static::deleting(fn () => throw new LogicException('File Search preparation history cannot be deleted.'));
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
