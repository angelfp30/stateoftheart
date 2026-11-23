<?php

namespace App\Models;

use App\Casts\ProtectedStoreEvidence;
use App\Enums\FileSearchOperationKind;
use App\Enums\FileSearchOperationState;
use Illuminate\Database\Eloquent\Attributes\Guarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Each row is an immutable intent or observation, never an overwritten attempt.
 *
 * @property int $id
 * @property int $run_id
 * @property int|null $run_document_id
 * @property int|null $intent_id
 * @property FileSearchOperationKind $kind
 * @property FileSearchOperationState $state
 * @property-read RunFileSearch $preparation
 * @property-read FileSearchOperation|null $intent
 */
#[Guarded(['*'])]
class FileSearchOperation extends Model
{
    public const UPDATED_AT = null;

    protected $dateFormat = 'Y-m-d H:i:s.uP';

    protected $visible = ['id', 'run_id', 'run_document_id', 'kind', 'state', 'error_code', 'created_at'];

    protected function casts(): array
    {
        return [
            'kind' => FileSearchOperationKind::class, 'state' => FileSearchOperationState::class,
            'reported_tokens' => 'integer', 'reserved_usd' => 'decimal:8', 'estimated_usd' => 'decimal:8',
            'received_store_evidence' => ProtectedStoreEvidence::class,
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $event): void {
            if ($event->getAttribute('received_store_evidence') !== null
                && ($event->state !== FileSearchOperationState::Uncertain || $event->kind !== FileSearchOperationKind::CreateStore || $event->intent_id === null)) {
                throw new LogicException('Response evidence requires an uncertain store observation.');
            }
            if ($event->intent_id !== null) {
                if (DB::transactionLevel() === 0) {
                    throw new LogicException('Appending observations requires a transaction.');
                }
                $intent = $event->intent()->lockForUpdate()->firstOrFail();
                if ($intent->intent_id !== null || $intent->state !== FileSearchOperationState::Prepared) {
                    throw new LogicException('An observation must refer to the original intent.');
                }
                $previous = $intent->observations()->orderByDesc('id')->first() ?? $intent;
                if (! $previous->state->canTransitionTo($event->state)) {
                    throw new LogicException('Invalid File Search operation observation.');
                }
                if (($event->created_at ?? now())->lt($previous->created_at)) {
                    throw new LogicException('An observation cannot precede its intent or previous observation.');
                }
            }
        });
        static::updating(fn () => throw new LogicException('File Search operation history is append-only.'));
        static::deleting(fn () => throw new LogicException('File Search operation history cannot be deleted.'));
    }

    /** @return BelongsTo<RunFileSearch, $this> */
    public function preparation(): BelongsTo
    {
        return $this->belongsTo(RunFileSearch::class, 'run_id', 'run_id');
    }

    /** @return BelongsTo<RunFileSearchDocument, $this> */
    public function document(): BelongsTo
    {
        return $this->belongsTo(RunFileSearchDocument::class, 'run_document_id', 'run_document_id');
    }

    /** @return BelongsTo<FileSearchOperation, $this> */
    public function intent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'intent_id');
    }

    /** @return HasMany<FileSearchOperation, $this> */
    public function observations(): HasMany
    {
        return $this->hasMany(self::class, 'intent_id');
    }
}
