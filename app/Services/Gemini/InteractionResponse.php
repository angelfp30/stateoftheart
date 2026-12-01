<?php

namespace App\Services\Gemini;

/** Interactions v1 decoding; never repairs scientific JSON or promotes partial output. */
final class InteractionResponse
{
    /** @param list<string> $models
     * @return array<string,mixed>|null
     */
    public static function decode(#[\SensitiveParameter] string $body, array $models, bool $retrieval = false): ?array
    {
        $response = json_decode($body, true);
        if (! is_array($response) || ! is_string($response['id'] ?? null)
            || preg_match('/\A[a-zA-Z0-9_-]{1,512}\z/', $response['id']) !== 1
            || ! in_array($response['model'] ?? null, $models, true)
            || ! in_array($response['status'] ?? null, ['completed', 'incomplete', 'failed', 'cancelled', 'in_progress', 'requires_action', 'requires_continuation'], true)
            || ! is_array($response['steps'] ?? null) || ! array_is_list($response['steps'])) {
            return null;
        }
        if ($response['status'] === 'completed' && ($response['errors'] ?? []) !== []) {
            return null;
        }
        $steps = [];
        $calls = [];
        $results = [];
        foreach ($response['steps'] as $step) {
            if (! is_array($step)) {
                return null;
            }
            if (($step['type'] ?? null) === 'user_input') {
                if (! is_array($step['content'] ?? null) || ! array_is_list($step['content'])) {
                    return null;
                }
                foreach ($step['content'] as $block) {
                    if (! is_array($block) || ($block['type'] ?? null) !== 'text' || ! is_string($block['text'] ?? null)) {
                        return null;
                    }
                }

                continue;
            }
            if (($step['type'] ?? null) === 'thought') {
                if (! self::validSignature($step['signature'] ?? null)
                    || ! is_array($step['summary'] ?? []) || ! array_is_list($step['summary'] ?? [])) {
                    return null;
                }

                // Retained in the original receipt, never concatenated with scientific output.
                continue;
            }
            if ($retrieval && in_array($step['type'] ?? null, ['file_search_call', 'file_search_result'], true)) {
                $call = $step['type'] === 'file_search_call';
                $id = $step[$call ? 'id' : 'call_id'] ?? null;
                if (! is_string($id) || preg_match('/\A[a-zA-Z0-9_-]{1,512}\z/', $id) !== 1
                    || ! self::validSignature($step['signature'] ?? null)
                    || ($call ? isset($calls[$id]) : (! isset($calls[$id]) || isset($results[$id])))) {
                    return null;
                }
                if ($call) {
                    $calls[$id] = true;
                } else {
                    $results[$id] = true;
                }
                // No continuation is sent. Opaque backend signatures are unnecessary in
                // scientific results; the original bytes remain in the hashed receipt.
                unset($step['signature']);
                $steps[] = $step;

                continue;
            }
            if (($step['type'] ?? null) !== 'model_output' || ! is_array($step['content'] ?? null) || ! array_is_list($step['content'])) {
                return null;
            }
            foreach ($step['content'] as $block) {
                if (! is_array($block) || ($block['type'] ?? null) !== 'text' || ! is_string($block['text'] ?? null)
                    || ! mb_check_encoding($block['text'], 'UTF-8') || ! is_array($block['annotations'] ?? [])
                    || ! array_is_list($block['annotations'] ?? []) || (! $retrieval && ($block['annotations'] ?? []) !== [])) {
                    return null;
                }
            }
            $steps[] = $step;
        }
        if ($response['status'] === 'completed' && array_diff_key($calls, $results) !== []) {
            return null;
        }
        $response['steps'] = $steps;

        return $response;
    }

    private static function validSignature(#[\SensitiveParameter] mixed $signature): bool
    {
        if ($signature === null) {
            return true; // Optional and nullable in the official Interactions response types.
        }
        if (! is_string($signature) || $signature === '') {
            return false;
        }
        $decoded = base64_decode($signature, true);

        return $decoded !== false && base64_encode($decoded) === $signature;
    }

    /** Provider fields remain independent: never sum totals and their components.
     * @return array<string,mixed>
     */
    public static function metadata(#[\SensitiveParameter] string $body, int $httpStatus, ?string $retryAfter = null): array
    {
        $decoded = json_decode($body, true);
        $response = is_array($decoded) ? $decoded : [];
        $raw = $response['usage'] ?? null;
        $usage = [];
        $invalid = $raw !== null && ! is_array($raw);
        $fields = ['total_input_tokens', 'total_output_tokens', 'total_thought_tokens', 'total_tokens',
            'total_cached_tokens', 'total_tool_use_tokens', 'initial_input_tokens'];
        foreach ($fields as $field) {
            $value = is_array($raw) ? ($raw[$field] ?? null) : null;
            $invalid = $invalid || ($value !== null && (! is_int($value) || $value < 0));
            $usage[$field] = is_int($value) && $value >= 0 ? $value : null;
        }
        foreach (['input_tokens_by_modality', 'output_tokens_by_modality', 'cached_tokens_by_modality', 'tool_use_tokens_by_modality'] as $field) {
            $value = is_array($raw) ? ($raw[$field] ?? null) : null;
            if ($value !== null && (! is_array($value) || ! array_is_list($value) || count($value) > 5)) {
                $invalid = true;
                $value = null;
            }
            $projected = [];
            foreach ($value ?? [] as $row) {
                if (! is_array($row) || ! in_array($row['modality'] ?? null, ['text', 'image', 'audio', 'video', 'document'], true)
                    || ! is_int($row['tokens'] ?? null) || $row['tokens'] < 0) {
                    $invalid = true;

                    continue;
                }
                if (isset($projected[$row['modality']])) {
                    $invalid = true;
                }
                $projected[$row['modality']] = ['modality' => $row['modality'], 'tokens' => $row['tokens']];
            }
            $usage[$field] = $value === null ? null : array_values($projected);
        }
        foreach (['total_input_tokens', 'total_output_tokens', 'total_thought_tokens'] as $field) {
            if ($usage['total_tokens'] !== null && $usage[$field] !== null && $usage[$field] > $usage['total_tokens']) {
                $invalid = true;
            }
        }
        if ($usage['total_tokens'] !== null && $usage['total_input_tokens'] !== null
            && $usage['total_output_tokens'] !== null && $usage['total_thought_tokens'] !== null
            && $usage['total_tokens'] < $usage['total_input_tokens'] + $usage['total_output_tokens'] + $usage['total_thought_tokens']) {
            $invalid = true;
        }
        if ($usage['total_cached_tokens'] !== null && $usage['total_input_tokens'] !== null
            && $usage['total_cached_tokens'] > $usage['total_input_tokens']) {
            $invalid = true;
        }
        if ($usage['initial_input_tokens'] !== null && $usage['total_input_tokens'] !== null
            && $usage['initial_input_tokens'] > $usage['total_input_tokens']) {
            $invalid = true;
        }
        $errors = [];
        foreach (is_array($response['errors'] ?? null) ? $response['errors'] : [] as $error) {
            if (is_array($error) && is_string($error['code'] ?? null) && strlen($error['code']) <= 256 && count($errors) < 16) {
                $errors[] = $error['code'];
            }
        }
        // The API does not expose a dedicated, universally attributable retrieved-context counter.
        $usage['retrieved_context_tokens'] = null;
        $status = $raw === null ? 'absent' : ($invalid ? 'inconsistent'
            : (count(array_filter(array_intersect_key($usage, array_flip($fields)), fn ($value) => $value !== null)) === count($fields) ? 'reported' : 'partial'));

        return ['interaction_id' => is_string($response['id'] ?? null) && strlen($response['id']) <= 512 ? $response['id'] : null,
            'returned_model' => is_string($response['model'] ?? null) && strlen($response['model']) <= 127 ? $response['model'] : null,
            'provider_error_codes' => $errors,
            'status' => is_string($response['status'] ?? null) && strlen($response['status']) <= 64 ? $response['status'] : null,
            'http_status' => $httpStatus, 'quota_limited' => $httpStatus === 429,
            'retry_after_seconds' => $retryAfter !== null && ctype_digit($retryAfter) && (float) $retryAfter <= 86400 ? (int) $retryAfter : null,
            'usage_status' => $status, 'usage' => $usage];
    }
}
