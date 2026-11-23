<?php

namespace App\Models;

use App\Services\FileSearch\OperationalPolicy;
use Illuminate\Database\Eloquent\Attributes\Guarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * @property array<string, int|null> $policy_snapshot
 * @property-read RunFileSearch|null $busyPreparation
 * @property-read FileSearchOperation|null $busyIntent
 */
#[Guarded(['*'])]
class FileSearchProviderControl extends Model
{
    protected $primaryKey = 'provider_project_key';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $dateFormat = 'Y-m-d H:i:s.uP';

    protected $visible = ['created_at', 'updated_at'];

    protected function casts(): array
    {
        return [
            'policy_snapshot' => 'array',
            'next_request_at' => 'immutable_datetime', 'paused_until' => 'immutable_datetime',
            'busy_since' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $control): void {
            if (! OperationalPolicy::validProjectKey($control->getKey())
                || ($control->exists && $control->isDirty(['provider_project_key', 'created_at']))) {
                throw new LogicException('Invalid or changed File Search provider identity.');
            }
            $control->policy_snapshot = OperationalPolicy::validate($control->policy_snapshot);
            $fields = ['busy_run_id', 'busy_intent_id', 'busy_token', 'busy_since'];
            $present = count(array_filter($fields, fn ($key) => $control->getAttribute($key) !== null));
            if (! in_array($present, [0, 4], true)) {
                throw new LogicException('Incomplete File Search provider permit.');
            }
            if ($present === 4) {
                $run = $control->busyPreparation()->firstOrFail();
                $intent = $control->busyIntent()->firstOrFail();
                if ($run->getAttribute('provider_project_key') !== $control->getKey()
                    || $run->getAttribute('lease_token') !== $control->getAttribute('busy_token')
                    || $intent->run_id !== $run->run_id || $intent->intent_id !== null) {
                    throw new LogicException('Invalid File Search provider permit binding.');
                }
            }
        });
        static::deleting(fn () => throw new LogicException('File Search provider controls cannot be deleted.'));
    }

    /** @return HasMany<RunFileSearch, $this> */
    public function preparations(): HasMany
    {
        return $this->hasMany(RunFileSearch::class, 'provider_project_key', 'provider_project_key');
    }

    /** @return BelongsTo<RunFileSearch, $this> */
    public function busyPreparation(): BelongsTo
    {
        return $this->belongsTo(RunFileSearch::class, 'busy_run_id', 'run_id');
    }

    /** @return BelongsTo<FileSearchOperation, $this> */
    public function busyIntent(): BelongsTo
    {
        return $this->belongsTo(FileSearchOperation::class, 'busy_intent_id');
    }
}
