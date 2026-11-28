<?php

namespace App\Models;

use App\Enums\DocumentStatus;
use App\Enums\PdfStructureStatus;
use App\Enums\TextDiagnostic;
use App\Support\BibliographicMetadata;
use Database\Factories\DocumentFactory;
use Illuminate\Database\Eloquent\Attributes\Guarded;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * @property array<string, mixed>|null $bibliographic_metadata
 * @property int $id
 * @property int $project_id
 * @property string $original_name
 * @property string $storage_disk
 * @property string $private_path
 * @property string $sha256
 * @property string $mime
 * @property int $size
 * @property DocumentStatus $status
 * @property PdfStructureStatus $pdf_structure_status
 * @property TextDiagnostic $text_diagnostic
 * @property string|null $error_code
 * @property string|null $diagnostic_code
 * @property string|null $local_parser_version
 * @property Carbon|null $local_inspected_at
 * @property string|null $upload_token
 * @property Carbon|null $upload_expires_at
 * @property-read Project $project
 */
#[Guarded(['*'])]
#[Hidden(['private_path', 'storage_disk', 'upload_token'])]
class Document extends Model
{
    /** @use HasFactory<DocumentFactory> */
    use HasFactory;

    // Preserve timestamptz instants regardless of the PostgreSQL session timezone.
    protected $dateFormat = 'Y-m-d H:i:sP';

    protected $attributes = [
        'status' => 'uploading',
        'pdf_structure_status' => 'not_checked',
        'text_diagnostic' => 'not_checked',
    ];

    protected function casts(): array
    {
        return [
            'status' => DocumentStatus::class,
            'pdf_structure_status' => PdfStructureStatus::class,
            'text_diagnostic' => TextDiagnostic::class,
            'size' => 'integer',
            'bibliographic_metadata' => 'array',
            'local_inspected_at' => 'datetime',
            'upload_expires_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $model): void {
            if ($model->isDirty('bibliographic_metadata')) {
                $model->bibliographic_metadata = BibliographicMetadata::validate($model->bibliographic_metadata);
            }
        });
        static::updating(function (self $document): void {
            if ($document->isDirty(['id', 'project_id', 'sha256', 'size', 'mime'])) {
                throw new LogicException('Document identity and content metadata are immutable.');
            }
            $original = DocumentStatus::from($document->getRawOriginal('status'));
            if ($document->isDirty('status') && ! $original->canTransitionTo($document->status)) {
                throw new LogicException('Invalid document state transition.');
            }
            if (! in_array($original, [DocumentStatus::Uploading, DocumentStatus::UploadFailed], true) && $document->isDirty(['private_path', 'storage_disk'])) {
                throw new LogicException('Published document storage is immutable.');
            }
        });
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** @return HasMany<RunDocument, $this> */
    public function runDocuments(): HasMany
    {
        return $this->hasMany(RunDocument::class);
    }

    /** @param Builder<Document> $query
     * @return Builder<Document>
     */
    public function scopeOwnedBy(Builder $query, User $user): Builder
    {
        return $query->whereHas('project', fn (Builder $project) => $project->where('user_id', $user->getKey()));
    }

    public function transitionTo(DocumentStatus $next): void
    {
        if (! $this->status->canTransitionTo($next)) {
            throw new LogicException('Invalid document state transition.');
        }
        $this->status = $next;
        if ($next !== DocumentStatus::Uploading) {
            $this->upload_token = null;
            $this->upload_expires_at = null;
        }
    }

    public function hasExpiredUploadReservation(): bool
    {
        return $this->status === DocumentStatus::Uploading
            && $this->upload_expires_at !== null
            && $this->upload_expires_at->lessThanOrEqualTo(now());
    }
}
