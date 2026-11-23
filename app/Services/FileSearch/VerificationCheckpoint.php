<?php

namespace App\Services\FileSearch;

use DateTimeImmutable;
use LogicException;
use Throwable;

final class VerificationCheckpoint
{
    public const MAX_BYTES = 16384;

    /** @return array<string, mixed> */
    public static function validate(#[\SensitiveParameter] mixed $value): array
    {
        $keys = ['version', 'phase', 'started_at', 'next_position', 'seen_run_document_ids', 'next_page_token', 'seen_page_token_hashes', 'page_count', 'last_checked_at'];
        try {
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

            return array_replace(array_fill_keys($keys, null), $value);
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
