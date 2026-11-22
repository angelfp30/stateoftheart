<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Guarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

/**
 * @property int $id
 * @property int $run_id
 * @property int $project_id
 * @property int $document_id
 * @property string $sha256_snapshot
 * @property string $original_name_snapshot
 * @property int $size_snapshot
 * @property string $mime_snapshot
 * @property int $position
 */
#[Guarded(['*'])]
class RunDocument extends Model
{
    public const UPDATED_AT = null;

    protected $dateFormat = 'Y-m-d H:i:s.uP';

    protected function casts(): array
    {
        return ['size_snapshot' => 'integer', 'position' => 'integer'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Selected analysis documents are immutable.'));
        static::deleting(fn () => throw new LogicException('Selected analysis documents cannot be deleted.'));
    }

    /** @return BelongsTo<AnalysisRun, $this> */
    public function run(): BelongsTo
    {
        return $this->belongsTo(AnalysisRun::class, 'run_id');
    }

    /** @return BelongsTo<Document, $this> */
    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }

    /** @return HasOne<RunFileSearchDocument, $this> */
    public function fileSearch(): HasOne
    {
        return $this->hasOne(RunFileSearchDocument::class, 'run_document_id');
    }
}
