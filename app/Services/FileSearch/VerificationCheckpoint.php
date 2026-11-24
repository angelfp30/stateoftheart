<?php

namespace App\Services\FileSearch;

use App\Models\RunFileSearch;
use DateTimeImmutable;
use LogicException;
use Throwable;

final class VerificationCheckpoint
{
    public const MAX_BYTES = 16384;

    /** Bind a journal observation to the exact durable checkpoint and frozen selection.
     * @param  array<string, mixed>  $checkpoint
     */
    public static function fingerprint(#[\SensitiveParameter] RunFileSearch $preparation, #[\SensitiveParameter] array $checkpoint): string
    {
        return hash('sha256', json_encode([
            'c6' => 1, 'run' => $preparation->run_id, 'store' => $preparation->remote_store_name,
            'input' => $preparation->run->input_fingerprint,
            'selection' => $preparation->run->runDocuments()->get()->map->only([
                'id', 'document_id', 'project_id', 'position', 'sha256_snapshot', 'size_snapshot', 'mime_snapshot', 'original_name_snapshot',
            ])->all(),
            'bindings' => $preparation->documents()->orderBy('run_document_id')->get()->map->only([
                'run_document_id', 'remote_store_name', 'remote_document_name', 'remote_operation_name', 'provider_state', 'status',
            ])->all(),
            'checkpoint' => self::validate($checkpoint),
        ], JSON_THROW_ON_ERROR));
    }

    public static function assertEvidence(#[\SensitiveParameter] RunFileSearch $preparation, bool $complete = false): void
    {
        $checkpoint = $preparation->getAttribute('verification_checkpoint');
        if ($checkpoint === null || $checkpoint['phase'] !== 'inventory'
            || $checkpoint['last_checked_at'] === null
            || ! $preparation->operations()->where('kind', 'get_store')->where('state', 'confirmed')
                ->where('remote_resource_name', $preparation->remote_store_name)->exists()
            || $preparation->operations()->where('kind', 'list_documents')->where('state', 'confirmed')->count() !== $checkpoint['page_count']) {
            throw new LogicException('Inventory evidence is incomplete.');
        }
        $latest = $preparation->operations()->whereIn('kind', ['get_store', 'list_documents'])->where('state', 'confirmed')->reorder()->latest('id')->first();
        if ($latest === null || $latest->getAttribute('request_fingerprint') !== self::fingerprint($preparation, $checkpoint)) {
            throw new LogicException('Inventory evidence does not match the checkpoint.');
        }
        if ($complete) {
            $ids = $preparation->run->runDocuments()->pluck('id')->all();
            if ($checkpoint['page_count'] < 1 || $checkpoint['next_page_token'] !== null
                || $checkpoint['next_position'] !== count($ids) + 1
                || count($checkpoint['seen_run_document_ids']) !== count($ids)
                || array_diff($ids, $checkpoint['seen_run_document_ids']) !== []) {
                throw new LogicException('Readiness requires a complete exact inventory.');
            }
        }
    }

    /** @return array<string, mixed> */
    public static function validate(#[\SensitiveParameter] mixed $value): array
    {
        $keys = ['version', 'phase', 'started_at', 'next_position', 'seen_run_document_ids', 'next_page_token', 'seen_page_token_hashes', 'page_count', 'last_checked_at'];
        try {
            // Preserve all C6 fields. D adds only its own protected, journal-bound cursor.
            $cleanup = array_key_exists('cleanup', is_array($value) ? $value : []) ? CleanupCheckpoint::validate($value['cleanup']) : null;
            if ($cleanup !== null) {
                unset($value['cleanup']);
            }
            if (! is_array($value) || count($value) !== count($keys) || array_diff(array_keys($value), $keys) !== []
                || $value['version'] !== 1 || ! in_array($value['phase'], ['store', 'documents', 'inventory'], true)
                || ! is_int($value['next_position']) || $value['next_position'] < 1 || $value['next_position'] > 51
                || ! is_int($value['page_count']) || $value['page_count'] < 0 || $value['page_count'] > 100) {
                self::invalid();
            }
            foreach (['seen_run_document_ids', 'seen_page_token_hashes'] as $key) {
                if (! is_array($value[$key]) || ! array_is_list($value[$key])
                    || count($value[$key]) > ($key === 'seen_run_document_ids' ? 50 : 100)
                    || count(array_unique($value[$key], SORT_REGULAR)) !== count($value[$key])) {
                    self::invalid();
                }
                foreach ($value[$key] as $item) {
                    if ($key === 'seen_run_document_ids' ? (! is_int($item) || $item < 1)
                        : (! is_string($item) || preg_match('/\A[0-9a-f]{64}\z/', $item) !== 1)) {
                        self::invalid();
                    }
                }
            }
            $token = $value['next_page_token'];
            if ($token !== null && (! is_string($token) || strlen($token) < 1 || strlen($token) > 4096 || preg_match('/[\x00-\x20\x7f-\xff]/', $token) !== 0)) {
                self::invalid();
            }
            if (count($value['seen_page_token_hashes']) > $value['page_count']
                || ($token !== null && $value['page_count'] === 0)
                || ($value['phase'] !== 'inventory' && ($token !== null || $value['page_count'] !== 0 || $value['seen_run_document_ids'] !== [] || $value['seen_page_token_hashes'] !== []))) {
                self::invalid();
            }
            $started = self::date($value['started_at']);
            if ($value['last_checked_at'] !== null && self::date($value['last_checked_at']) < $started) {
                self::invalid();
            }
            if (strlen(json_encode($value, JSON_THROW_ON_ERROR)) > self::MAX_BYTES) {
                self::invalid();
            }

            $result = array_replace(array_fill_keys($keys, null), $value, $cleanup === null ? [] : ['cleanup' => $cleanup]);
            if (strlen(json_encode($result, JSON_THROW_ON_ERROR)) > self::MAX_BYTES) {
                self::invalid();
            }

            return $result;
        } catch (Throwable) {
            self::invalid();
        }
    }

    private static function date(#[\SensitiveParameter] mixed $value): DateTimeImmutable
    {
        if (! is_string($value) || preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z\z/', $value) !== 1) {
            self::invalid();
        }
        $date = new DateTimeImmutable($value);
        if ($date->format('Y-m-d\TH:i:s\Z') !== $value) {
            self::invalid();
        }

        return $date;
    }

    private static function invalid(): never
    {
        throw new LogicException('Invalid File Search verification checkpoint.');
    }
}
