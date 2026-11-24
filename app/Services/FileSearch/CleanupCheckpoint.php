<?php

namespace App\Services\FileSearch;

use App\Models\RunFileSearch;
use LogicException;

final class CleanupCheckpoint
{
    /** @return array<string, mixed> */
    public static function initial(): array
    {
        return ['version' => 1, 'phase' => 'store', 'run_document_id' => null, 'pending_delete_intent_id' => null,
            'last_intent_id' => null, 'page_count' => 0, 'next_page_token' => null, 'seen_page_token_hashes' => [], 'unexpected_document_names' => []];
    }

    /** @return array<string, mixed> */
    public static function validate(#[\SensitiveParameter] mixed $value): array
    {
        $defaults = self::initial();
        if (! is_array($value) || count($value) !== count($defaults) || array_diff(array_keys($value), array_keys($defaults)) !== []
            || $value['version'] !== 1 || ! in_array($value['phase'], ['store', 'document_get', 'document_delete', 'document_absence', 'inventory', 'store_delete', 'store_absence', 'completed'], true)
            || ! is_int($value['page_count']) || $value['page_count'] < 0 || $value['page_count'] > 100) {
            throw new LogicException('Invalid cleanup checkpoint.');
        }
        foreach (['run_document_id', 'pending_delete_intent_id', 'last_intent_id'] as $key) {
            if ($value[$key] !== null && (! is_int($value[$key]) || $value[$key] < 1)) {
                throw new LogicException('Invalid cleanup binding.');
            }
        }
        $token = $value['next_page_token'];
        if ($token !== null && (! is_string($token) || strlen($token) < 1 || strlen($token) > 4096 || preg_match('/[\x00-\x20\x7f-\xff]/', $token)
            || $value['phase'] !== 'inventory' || $value['page_count'] === 0)) {
            throw new LogicException('Invalid cleanup cursor.');
        }
        $hashes = $value['seen_page_token_hashes'];
        if (! is_array($hashes) || ! array_is_list($hashes) || count($hashes) > $value['page_count'] || count(array_unique($hashes, SORT_REGULAR)) !== count($hashes)) {
            throw new LogicException('Invalid cleanup pagination.');
        }
        foreach ($hashes as $hash) {
            if (! is_string($hash) || preg_match('/\A[0-9a-f]{64}\z/', $hash) !== 1) {
                throw new LogicException('Invalid cleanup pagination.');
            }
        }
        if ((str_starts_with($value['phase'], 'document_')) !== ($value['run_document_id'] !== null)
            || (in_array($value['phase'], ['document_absence', 'store_absence'], true) !== ($value['pending_delete_intent_id'] !== null))
            || ! is_array($value['unexpected_document_names']) || ! array_is_list($value['unexpected_document_names'])
            || count($value['unexpected_document_names']) > 20) {
            throw new LogicException('Invalid cleanup state.');
        }
        foreach ($value['unexpected_document_names'] as $name) {
            if (! is_string($name) || preg_match('~\AfileSearchStores/[a-z0-9-]{1,40}/documents/[a-z0-9-]{1,40}\z~', $name) !== 1) {
                throw new LogicException('Invalid cleanup inventory evidence.');
            }
        }

        return array_replace($defaults, $value);
    }

    /** @param array<string, mixed> $checkpoint */
    public static function fingerprint(#[\SensitiveParameter] RunFileSearch $preparation, #[\SensitiveParameter] array $checkpoint): string
    {
        return hash('sha256', json_encode(['d' => 1, 'run' => $preparation->run_id,
            'provider' => $preparation->getAttribute('provider_project_key'), 'store' => $preparation->remote_store_name,
            'input' => $preparation->run->input_fingerprint,
            'bindings' => $preparation->documents()->orderBy('run_document_id')->get()->map->only([
                'run_document_id', 'remote_store_name', 'remote_document_name', 'remote_operation_name',
            ])->all(), 'checkpoint' => self::validate($checkpoint)], JSON_THROW_ON_ERROR));
    }
}
