<?php

namespace App\Services\FileSearch;

use LogicException;

final class OperationalPolicy
{
    /** Synthetic five-PDF policy only; never a production quota or billing promise.
     * @return array<string, int|null>
     */
    public static function inventorySimulation(): array
    {
        return self::configured('projects/123456789012', array_replace(self::defaults(), [
            'min_request_interval_seconds' => 1, 'max_requests_per_window' => 106,
            'request_window_seconds' => 3600, 'max_requests_per_preparation' => 86,
            'max_polls_per_document' => 12, 'max_pages_per_verification' => 10,
            'document_window_seconds' => 300, 'preparation_window_seconds' => 3600,
            'max_input_bytes' => 1048576, 'cleanup_request_reserve' => 20,
        ]));
    }

    /** @return array<string, int|null> */
    public static function defaults(): array
    {
        return [
            'version' => 1,
            'max_concurrent_requests' => 1,
            'min_request_interval_seconds' => null,
            'max_requests_per_window' => 0,
            'request_window_seconds' => 0,
            'max_requests_per_preparation' => 0,
            'max_polls_per_document' => 0,
            'max_pages_per_verification' => 0,
            'document_window_seconds' => 0,
            'preparation_window_seconds' => 0,
            'max_input_bytes' => 0,
            'cleanup_request_reserve' => 0,
        ];
    }

    public static function validProjectKey(#[\SensitiveParameter] mixed $key): bool
    {
        // Explicit Google project number; never an API key, user ID or inferred alias.
        return is_string($key) && preg_match('~\Aprojects/[1-9][0-9]{0,19}\z~', $key) === 1;
    }

    /** @return array<string, int|null> */
    public static function validate(#[\SensitiveParameter] mixed $policy): array
    {
        $defaults = self::defaults();
        if (! is_array($policy) || count($policy) !== count($defaults)
            || array_diff(array_keys($policy), array_keys($defaults)) !== []
            || ($policy['version'] ?? null) !== 1 || ($policy['max_concurrent_requests'] ?? null) !== 1) {
            self::invalid();
        }
        foreach ($defaults as $key => $unused) {
            $value = $policy[$key];
            if ($key === 'min_request_interval_seconds' && $value === null) {
                continue;
            }
            if (! is_int($value) || $value < 0 || $value > 2147483647
                || ($key === 'min_request_interval_seconds' && $value < 1)) {
                self::invalid();
            }
        }
        if ($policy['max_pages_per_verification'] > 100 || $policy['max_input_bytes'] > 262144000
            || $policy['max_polls_per_document'] > $policy['max_requests_per_preparation']
            || $policy['max_pages_per_verification'] > $policy['max_requests_per_preparation']
            || $policy['cleanup_request_reserve'] > $policy['max_requests_per_window']
            || $policy['document_window_seconds'] > $policy['preparation_window_seconds']) {
            self::invalid();
        }

        return array_replace($defaults, $policy);
    }

    /** Validate a future admission configuration without acquiring or reserving anything.
     * @return array<string, int|null>
     */
    public static function configured(#[\SensitiveParameter] mixed $projectKey, #[\SensitiveParameter] mixed $policy): array
    {
        $policy = self::validate($policy);
        if (! self::validProjectKey($projectKey)) {
            self::invalid();
        }
        foreach ($policy as $value) {
            if ($value === null || $value < 1) {
                self::invalid();
            }
        }
        if ($policy['max_requests_per_window'] < $policy['max_requests_per_preparation'] + $policy['cleanup_request_reserve']) {
            self::invalid();
        }

        return $policy;
    }

    private static function invalid(): never
    {
        throw new LogicException('Invalid File Search operational policy.');
    }
}
