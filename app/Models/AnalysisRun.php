<?php

namespace App\Models;

use App\Enums\AnalysisRunStatus;
use App\Services\Analysis\ScientificContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Guarded;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

/**
 * @property int $id
 * @property int $project_id
 * @property string $idempotency_key
 * @property string $input_fingerprint
 * @property string $topic_snapshot
 * @property array<string, mixed> $configuration_snapshot
 * @property AnalysisRunStatus $status
 * @property string|null $error_code
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $interrupted_at
 * @property CarbonImmutable|null $finished_at
 * @property-read Project $project
 */
#[Guarded(['*'])]
class AnalysisRun extends Model
{
    protected $dateFormat = 'Y-m-d H:i:s.uP';

    protected $attributes = ['status' => 'queued'];

    protected function casts(): array
    {
        return [
            'status' => AnalysisRunStatus::class,
            'configuration_snapshot' => 'array',
            'started_at' => 'immutable_datetime',
            'interrupted_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
            'web_requested_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $run): void {
            if ($run->isDirty(['id', 'project_id', 'idempotency_key', 'input_fingerprint', 'topic_snapshot', 'configuration_snapshot', 'created_at'])) {
                throw new LogicException('Analysis input snapshots are immutable.');
            }
            if ($run->isDirty('status') && $run->status === AnalysisRunStatus::Completed
                && RunScientificProcessing::query()->whereKey($run->id)->exists()) {
                (ScientificContext::current() ?? throw new LogicException('Integrated completion requires its fenced coordinator.'))->assertCompletion($run);
            }
            if ($run->getRawOriginal('web_requested_at') !== null && $run->isDirty(['web_requested_at', 'web_authorization_sha256'])) {
                throw new LogicException('Web execution requests are immutable.');
            }
            $original = AnalysisRunStatus::from($run->getRawOriginal('status'));
            if ($run->isDirty('status') && ! $original->canTransitionTo($run->status)) {
                throw new LogicException('Invalid analysis state transition.');
            }
            if ($run->isDirty('started_at') && $run->getRawOriginal('started_at') !== null) {
                throw new LogicException('The first analysis start is immutable.');
            }
            if (in_array($original, [AnalysisRunStatus::Completed, AnalysisRunStatus::Failed, AnalysisRunStatus::Cancelled], true) && $run->isDirty()) {
                throw new LogicException('Terminal analyses are immutable.');
            }
        });
        static::deleting(fn () => throw new LogicException('Analysis deletion is not enabled.'));
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** @return HasMany<RunDocument, $this> */
    public function runDocuments(): HasMany
    {
        return $this->hasMany(RunDocument::class, 'run_id')->orderBy('position');
    }

    /** @return HasOne<RunFileSearch, $this> */
    public function fileSearch(): HasOne
    {
        return $this->hasOne(RunFileSearch::class, 'run_id');
    }

    /** @param Builder<AnalysisRun> $query
     * @return Builder<AnalysisRun>
     */
    public function scopeOwnedBy(Builder $query, User $user): Builder
    {
        return $query->whereHas('project', fn (Builder $project) => $project->where('user_id', $user->id));
    }

    public function transitionTo(AnalysisRunStatus $next, ?string $errorCode = null): void
    {
        if (! $this->status->canTransitionTo($next)) {
            throw new LogicException('Invalid analysis state transition.');
        }
        $needsError = in_array($next, [AnalysisRunStatus::Interrupted, AnalysisRunStatus::Failed], true);
        if (($needsError && ($errorCode === null || preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $errorCode) !== 1)) || (! $needsError && $errorCode !== null)) {
            throw new LogicException('Invalid analysis error code.');
        }
        $now = now();
        $this->status = $next;
        $this->error_code = $errorCode;
        if ($next === AnalysisRunStatus::Running && $this->started_at === null) {
            $this->started_at = $now;
        }
        if ($next === AnalysisRunStatus::Interrupted) {
            $this->interrupted_at = $now;
        }
        if (in_array($next, [AnalysisRunStatus::Completed, AnalysisRunStatus::Failed, AnalysisRunStatus::Cancelled], true)) {
            $this->finished_at = $now;
        }
    }
}
