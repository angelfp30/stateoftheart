<?php

namespace App\Services\Analysis;

use App\Models\RunScientificProcessing;
use App\Models\RunStage;
use App\Services\FileSearch\FileSearchTrial;
use App\Services\Gemini\InteractionResponse;
use App\Support\PrivateRuntimeDirectory;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Throwable;

/** One immutable private receipt per unit. Its maximum logical size is reserved before HTTP. */
final class ScientificReceipt
{
    public const OVERHEAD = 16384;

    /** @param array<string,mixed> $snapshot */
    public static function reservation(array $snapshot): int
    {
        return (int) ceil($snapshot['limits']['response_bytes'] / 3) * 4 + self::OVERHEAD;
    }

    private function path(RunScientificProcessing $processing, RunStage $stage): string
    {
        return 'private/scientific-receipts/'.$processing->run_id.'/'.$processing->fingerprint.'/'.$stage->id.'.enc';
    }

    /** @return array<string,mixed> */
    public function record(#[\SensitiveParameter] ScientificContext $context, #[\SensitiveParameter] Response $response, bool $eligible): array
    {
        $processing = RunScientificProcessing::query()->findOrFail($context->runId);
        $stage = RunStage::query()->findOrFail($context->stageId);
        $raw = $response->body();
        if ($stage->run_id !== $context->runId || $stage->sending_at === null || $stage->request_sha256 === null
            || strlen($raw) > $processing->snapshot['limits']['response_bytes']) {
            throw new ScientificFailure('receipt_identity_or_size');
        }
        ScientificPayloadSafety::check($raw, 'receipt_record', $response->status(), $context->runId, $stage->id, $processing->snapshot, $stage->stage === 'F2.4');
        $receipt = ['version' => 1, 'run_id' => $context->runId, 'stage_id' => $context->stageId,
            'generation' => $context->generation, 'admission_sha256' => $processing->fingerprint,
            'request_sha256' => $stage->request_sha256, 'response_sha256' => hash('sha256', $raw),
            'http_status' => $response->status(), 'body_base64' => base64_encode($raw),
            'publication_eligible' => $eligible,
            'provider' => InteractionResponse::metadata($raw, $response->status(), $response->header('Retry-After'))];
        if (($processing->snapshot['authorization_ref'] ?? null) !== null) {
            $receipt['provider']['input_volume'] = FileSearchTrial::inputVolume(
                json_decode($stage->request_body, true, 512, JSON_THROW_ON_ERROR));
        }
        $bytes = json_encode($receipt, JSON_THROW_ON_ERROR);
        if (strlen($bytes) > self::reservation($processing->snapshot)) {
            throw new ScientificFailure('receipt_size_limit');
        }
        $disk = Storage::disk('local');
        $path = $this->path($processing, $stage);
        if ($disk->exists($path)) {
            $previous = $this->read($processing, $stage);
            if ($previous !== $receipt) {
                throw new ScientificFailure('receipt_conflict');
            }

            return $previous;
        }
        PrivateRuntimeDirectory::ensure($disk, dirname($path));
        $handle = @fopen($disk->path($path), 'x+b');
        if ($handle === false) {
            throw new ScientificFailure('receipt_storage');
        }
        try {
            $encrypted = Crypt::encryptString($bytes);
            if (fwrite($handle, $encrypted) !== strlen($encrypted) || ! fflush($handle) || ! fsync($handle)) {
                throw new ScientificFailure('receipt_storage');
            }
        } finally {
            fclose($handle);
        }

        return $receipt;
    }

    /** Read only: no HTTP, reissue, terminal rewrite or promotion.
     * @return array<string,mixed>|null
     */
    public function read(#[\SensitiveParameter] RunScientificProcessing $processing, #[\SensitiveParameter] RunStage $stage): ?array
    {
        $disk = Storage::disk('local');
        $path = $this->path($processing, $stage);
        if (! $disk->exists($path)) {
            return null;
        }
        try {
            if ($disk->size($path) > 2 * self::reservation($processing->snapshot) + self::OVERHEAD) {
                throw new ScientificFailure('receipt_integrity');
            }
            $bytes = Crypt::decryptString($disk->get($path));
            $receipt = json_decode($bytes, true, 512, JSON_THROW_ON_ERROR);
            $raw = is_array($receipt) ? base64_decode($receipt['body_base64'] ?? '', true) : false;
            if (strlen($bytes) > self::reservation($processing->snapshot) || ! is_array($receipt) || $raw === false
                || ($receipt['version'] ?? null) !== 1 || ($receipt['run_id'] ?? null) !== $processing->run_id
                || ($receipt['stage_id'] ?? null) !== $stage->id || ($receipt['admission_sha256'] ?? null) !== $processing->fingerprint
                || ($receipt['request_sha256'] ?? null) !== $stage->request_sha256
                || ! is_int($receipt['generation'] ?? null) || ! is_bool($receipt['publication_eligible'] ?? null)
                || ! is_int($receipt['http_status'] ?? null) || $receipt['http_status'] < 100 || $receipt['http_status'] > 599
                || ! hash_equals($receipt['response_sha256'] ?? '', hash('sha256', $raw))) {
                throw new ScientificFailure('receipt_integrity');
            }
            ScientificPayloadSafety::check($raw, 'receipt_read', $receipt['http_status'], $processing->run_id, $stage->id, $processing->snapshot, $stage->stage === 'F2.4');

            return $receipt;
        } catch (Throwable) {
            throw new ScientificFailure('receipt_integrity');
        }
    }
}
