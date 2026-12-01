<?php

namespace App\Services\Analysis;

use App\Services\Gemini\InteractionResponse;
use Illuminate\Support\Facades\Log;
use SensitiveParameter;
use Throwable;

/** Credential barrier. Scan projections never replace retained bytes or their hashes. */
final class ScientificPayloadSafety
{
    /** @param array<string,mixed>|null $profile */
    public static function check(#[SensitiveParameter] string $bytes, string $phase = 'payload', ?int $httpStatus = null,
        ?int $runId = null, ?int $stageId = null, #[SensitiveParameter] ?array $profile = null, bool $retrieval = false): void
    {
        try {
            $scan = $bytes;
            // Only a validated provider response can give these typed fields opaque semantics.
            if (in_array($phase, ['http_response', 'receipt_record', 'receipt_read'], true)
                && $profile !== null && ScientificProfile::provider($profile)
                && strlen($bytes) <= $profile['limits']['response_bytes']
                && InteractionResponse::decode($bytes, $profile['accepted_response_models'], $retrieval) !== null) {
                self::uniqueKeys($bytes);
                $response = json_decode($bytes, true, 512, JSON_THROW_ON_ERROR);
                foreach ($response['steps'] as $index => &$step) {
                    if (($step['type'] === 'thought' || ($retrieval && in_array($step['type'], ['file_search_call', 'file_search_result'], true)))
                        && isset($step['signature'])) {
                        // A whole plaintext API-key-shaped value is never treated as opaque.
                        if (preg_match('/\AAIza[a-z0-9_-]{20,}={0,2}\z/i', $step['signature']) === 1) {
                            self::reject('text.google_api_key', '$.steps['.$index.'].signature');
                        }
                        // Canonical encoding alone is insufficient: inspect decoded bytes too.
                        $decoded = base64_decode($step['signature'], true);
                        if ($decoded === false) {
                            self::reject('signature.invalid_encoding', '$.steps['.$index.'].signature');
                        }
                        self::scan($decoded, '$.steps['.$index.'].signature~base64');
                        $step['signature'] = '[opaque provider signature]';
                    }
                }
                unset($step);
                $scan = json_encode($response, JSON_THROW_ON_ERROR);
            }
            self::scan($scan);
        } catch (ScientificFailure $failure) {
            $diagnostic = [...$failure->diagnostic, 'phase' => $phase, 'http_status' => $httpStatus,
                'body_bytes' => strlen($bytes), 'body_sha256' => hash('sha256', $bytes), 'run_id' => $runId, 'stage_id' => $stageId];
            try {
                Log::warning('scientific_payload_rejected', $diagnostic);
            } catch (Throwable) {
                // A logging failure must never admit rejected bytes or change the failure code.
            }
            throw new ScientificFailure('sensitive_payload_rejected', $diagnostic);
        }
    }

    /** A decoded projection must not hide an earlier duplicate property's credentials. */
    private static function uniqueKeys(#[SensitiveParameter] string $bytes): void
    {
        $objects = [];
        $length = strlen($bytes);
        for ($offset = 0; $offset < $length; $offset++) {
            $char = $bytes[$offset];
            if ($char === '{') {
                $objects[] = [];
            } elseif ($char === '}') {
                array_pop($objects);
            } elseif ($char === '"') {
                $start = $offset;
                for ($offset++; $offset < $length; $offset++) {
                    if ($bytes[$offset] === '\\') {
                        $offset++; // JSON was already decoded successfully; skip its escaped byte.
                    } elseif ($bytes[$offset] === '"') {
                        break;
                    }
                }
                $next = $offset + 1;
                while ($next < $length && str_contains(" \t\r\n", $bytes[$next])) {
                    $next++;
                }
                if ($next < $length && $bytes[$next] === ':') {
                    $key = json_decode(substr($bytes, $start, $offset - $start + 1), true, 512, JSON_THROW_ON_ERROR);
                    $index = count($objects) - 1;
                    if (isset($objects[$index][$key])) {
                        self::reject('json.duplicate_key', '$');
                    }
                    $objects[$index][$key] = true;
                }
            }
        }
    }

    private static function scan(#[SensitiveParameter] string $bytes, string $path = '$', int $depth = 0): void
    {
        if ($depth > 64) {
            self::reject('payload.depth_limit', $path);
        }
        $decoded = json_decode($bytes, true, 512);
        if (is_array($decoded)) {
            self::walk($decoded, $path, $depth + 1);
        }
        $rules = [
            'text.bearer' => '/Bearer\s+[a-z0-9._~+\/-]+/i',
            'text.google_api_key' => '/AIza[a-z0-9_-]{20,}/i',
            'text.private_key' => '/-----BEGIN [A-Z ]*PRIVATE KEY/i',
            'text.credential_assignment' => '/["\x27]?(?:api[_-]?key|access[_-]?token|refresh[_-]?token|authorization|password|secret)["\x27]?\s*[:=]/i',
        ];
        foreach ($rules as $rule => $pattern) {
            if (preg_match($pattern, $bytes) === 1) {
                self::reject($rule, $path);
            }
        }
    }

    /** @param array<array-key,mixed> $values */
    private static function walk(#[SensitiveParameter] array $values, string $path, int $depth): void
    {
        if ($depth > 64) {
            self::reject('payload.depth_limit', $path);
        }
        foreach ($values as $key => $value) {
            // Unknown property names can themselves contain secrets. Never log them.
            $known = ['steps', 'type', 'signature', 'summary', 'content', 'text', 'annotations', 'input', 'result',
                'source', 'file_name', 'document_uri', 'custom_metadata', 'usage', 'errors', 'message', 'code', 'model', 'id', 'status'];
            $location = substr($path.(is_int($key) ? '['.$key.']' : '.'.(in_array($key, $known, true) ? $key : '*')), 0, 256);
            if (is_string($key) && preg_match('/\A(?:api[_-]?key|access[_-]?token|refresh[_-]?token|authorization|password|secret|headers)\z/i', $key) === 1) {
                $rule = strtolower(str_replace(['_', '-'], '', $key));
                self::reject('key.'.$rule, $location);
            }
            if (is_array($value)) {
                self::walk($value, $location, $depth + 1);
            } elseif (is_string($value)) {
                self::scan($value, $location, $depth + 1);
            }
        }
    }

    private static function reject(string $rule, string $location): never
    {
        throw new ScientificFailure('sensitive_payload_rejected', ['rule' => $rule, 'location' => $location]);
    }
}
