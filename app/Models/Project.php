<?php

namespace App\Models;

use App\Enums\ProjectStatus;
use Database\Factories\ProjectFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * @property int $id
 * @property int $user_id
 * @property string $title
 * @property string|null $research_topic
 * @property ProjectStatus $status
 * @property-read User $user
 */
#[Fillable(['title', 'research_topic'])]
class Project extends Model
{
    /** @use HasFactory<ProjectFactory> */
    use HasFactory;

    protected $attributes = ['status' => 'draft'];

    protected function casts(): array
    {
        return ['status' => ProjectStatus::class];
    }

    protected static function booted(): void
    {
        static::updating(function (self $project): void {
            if ($project->isDirty('status') && ! ProjectStatus::from($project->getRawOriginal('status'))->canTransitionTo($project->status)) {
                throw new LogicException('Invalid project state transition.');
            }
            if ($project->isDirty(['id', 'user_id'])) {
                throw new LogicException('Project identity and ownership are immutable.');
            }
        });
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<Document, $this> */
    public function documents(): HasMany
    {
        return $this->hasMany(Document::class);
    }

    /** @return HasMany<AnalysisRun, $this> */
    public function analyses(): HasMany
    {
        return $this->analysisRuns();
    }

    /** @return HasMany<AnalysisRun, $this> */
    public function analysisRuns(): HasMany
    {
        return $this->hasMany(AnalysisRun::class);
    }

    /** @param Builder<Project> $query
     * @return Builder<Project>
     */
    public function scopeOwnedBy(Builder $query, User $user): Builder
    {
        return $query->where('user_id', $user->getKey());
    }

    public function transitionTo(ProjectStatus $next): void
    {
        if (! $this->status->canTransitionTo($next)) {
            throw new LogicException('Invalid project state transition.');
        }
        $this->status = $next;
    }
}
