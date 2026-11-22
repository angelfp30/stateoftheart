<?php

namespace App\Models;

use App\Enums\FileSearchDocumentStatus;
use Illuminate\Database\Eloquent\Attributes\Guarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * @property int $run_document_id
 * @property int $run_id
 * @property FileSearchDocumentStatus $status
 * @property-read RunFileSearch $preparation
 * @property-read RunDocument $runDocument
 */
#[Guarded(['*'])]
class RunFileSearchDocument extends Model
{
    protected $primaryKey = 'run_document_id';

    public $incrementing = false;

    protected $dateFormat = 'Y-m-d H:i:s.uP';

    protected $attributes = ['status' => 'pending'];

    protected $visible = ['run_document_id', 'run_id', 'status', 'active_at', 'deleted_at', 'created_at', 'updated_at'];

    protected function casts(): array
    {
        return ['status' => FileSearchDocumentStatus::class, 'active_at' => 'immutable_datetime', 'deleted_at' => 'immutable_datetime'];
    }

    protected static function booted(): void
    {
        static::creating(function (self $document): void {
            if ($document->status !== FileSearchDocumentStatus::Pending
                || $document->getAttribute('remote_document_name') !== null
                || $document->getAttribute('remote_operation_name') !== null) {
                throw new LogicException('A local document association starts pending.');
            }
        });
        static::updating(function (self $document): void {
            if ($document->isDirty(['run_id', 'run_document_id', 'correlation_key', 'created_at'])) {
                throw new LogicException('File Search document identity is immutable.');
            }
            foreach (['remote_store_name', 'remote_document_name', 'remote_operation_name', 'active_at', 'deleted_at'] as $field) {
                if ($document->isDirty($field) && $document->getRawOriginal($field) !== null) {
                    throw new LogicException('Confirmed File Search document bindings are immutable.');
                }
            }
            if ($document->isDirty('status') && ! FileSearchDocumentStatus::from($document->getRawOriginal('status'))->canTransitionTo($document->status)) {
                throw new LogicException('Invalid File Search document transition.');
            }
            if ($document->getRawOriginal('status') === 'deleted' && $document->isDirty()) {
                throw new LogicException('Deleted remote document history is immutable.');
            }
        });
        static::deleting(fn () => throw new LogicException('File Search document history cannot be deleted.'));
    }

    /** @return BelongsTo<RunFileSearch, $this> */
    public function preparation(): BelongsTo
    {
        return $this->belongsTo(RunFileSearch::class, 'run_id', 'run_id');
    }

    /** @return BelongsTo<RunDocument, $this> */
    public function runDocument(): BelongsTo
    {
        return $this->belongsTo(RunDocument::class, 'run_document_id');
    }

    /** @return HasMany<FileSearchOperation, $this> */
    public function operations(): HasMany
    {
        return $this->hasMany(FileSearchOperation::class, 'run_document_id', 'run_document_id')->orderBy('id');
    }
}
