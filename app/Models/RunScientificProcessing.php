<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Guarded;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * @property int $run_id
 * @property int $requested_by_user_id
 * @property array<string,mixed> $snapshot
 * @property array<string,mixed>|null $continuation_snapshot
 * @property string $fingerprint
 * @property string $status
 * @property int $generation
 * @property string|null $lease_token
 * @property CarbonImmutable|null $lease_expires_at
 * @property CarbonImmutable|null $next_action_at
 * @property CarbonImmutable|null $deadline_at
 * @property CarbonImmutable|null $revoked_at
 * @property int $requests_reserved
 * @property int $output_tokens_reserved
 * @property int $input_bytes
 * @property int $persisted_bytes
 * @property string|null $error_code
 */
#[Guarded(['*'])]
final class RunScientificProcessing extends Model
{
    protected $table = 'run_scientific_processing';

    protected $primaryKey = 'run_id';

    public $incrementing = false;

    protected $dateFormat = 'Y-m-d H:i:s.uP';

    protected $visible = ['run_id', 'status'];

    protected function casts(): array
    {
        return ['snapshot' => 'array', 'continuation_snapshot' => 'array', 'next_action_at' => 'immutable_datetime', 'lease_expires_at' => 'immutable_datetime',
            'deadline_at' => 'immutable_datetime', 'revoked_at' => 'immutable_datetime'];
    }

    protected static function booted(): void
    {
        self::updating(function (self $row): void {
            if ($row->generation < $row->getRawOriginal('generation')) {
                throw new LogicException('Scientific generations cannot move backwards.');
            }
            foreach (['requests_reserved', 'output_tokens_reserved', 'input_bytes', 'persisted_bytes'] as $counter) {
                if ($row->getAttribute($counter) < $row->getRawOriginal($counter)) {
                    throw new LogicException('Scientific reservations cannot be refunded.');
                }
            }
            if ($row->isDirty(['run_id', 'requested_by_user_id', 'snapshot', 'fingerprint', 'created_at'])
                || ($row->isDirty('continuation_snapshot') && $row->getRawOriginal('continuation_snapshot') !== null)
                || ($row->isDirty('deadline_at') && $row->getRawOriginal('deadline_at') !== null)
                || ($row->isDirty('revoked_at') && $row->getRawOriginal('revoked_at') !== null)) {
                throw new LogicException('Scientific admission is immutable.');
            }
        });
        self::deleting(fn () => throw new LogicException('Scientific history cannot be deleted.'));
    }
}
