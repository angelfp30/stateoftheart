<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Guarded;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * @property int $id
 * @property int $run_id
 * @property int|null $run_document_id
 * @property string $stage
 * @property int $position
 * @property string $state
 * @property array<int,array<string,mixed>>|null $dependencies
 * @property string|null $request_body
 * @property string|null $request_sha256
 * @property string|null $response_body
 * @property string|null $response_sha256
 * @property int|null $http_status
 * @property string|null $result_body
 * @property string|null $result_sha256
 * @property int $persisted_bytes
 * @property int $deliveries
 * @property string|null $error_code
 */
#[Guarded(['*'])]
final class RunStage extends Model
{
    protected $dateFormat = 'Y-m-d H:i:s.uP';

    protected $visible = ['id', 'run_id', 'stage', 'state', 'run_document_id'];

    protected function casts(): array
    {
        return ['dependencies' => 'array', 'sending_at' => 'immutable_datetime', 'completed_at' => 'immutable_datetime'];
    }

    protected static function booted(): void
    {
        self::updating(function (self $row): void {
            $allowed = [
                'pending' => ['prepared', 'completed', 'failed', 'blocked'],
                'prepared' => ['sending', 'failed', 'blocked'],
                'sending' => ['response_recorded', 'failed', 'uncertain'],
                'response_recorded' => ['completed', 'failed'],
                'completed' => [], 'failed' => [], 'uncertain' => [], 'blocked' => [],
            ];
            if ($row->isDirty('state') && ! in_array($row->state, $allowed[$row->getRawOriginal('state')] ?? [], true)) {
                throw new LogicException('Invalid scientific unit transition.');
            }
            if ($row->isDirty(['id', 'run_id', 'run_document_id', 'stage', 'position', 'created_at'])
                || (in_array($row->getRawOriginal('state'), ['completed', 'failed', 'uncertain', 'blocked'], true) && $row->isDirty())) {
                throw new LogicException('Scientific unit identity and confirmed results are immutable.');
            }
            foreach (['request_body', 'request_sha256', 'response_body', 'response_sha256', 'result_body', 'result_sha256', 'dependencies', 'sending_at'] as $field) {
                if ($row->getRawOriginal($field) !== null && $row->isDirty($field)) {
                    throw new LogicException('Scientific observations cannot be replaced.');
                }
            }
        });
        self::deleting(fn () => throw new LogicException('Scientific history cannot be deleted.'));
    }
}
