<?php

namespace App\Services\FileSearch;

use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;
use stdClass;
use Throwable;

/** Allowlisted metadata only; diagnostic failures never hide the original failure. */
final class GatewayDiagnostic
{
    public static function record(?int $run, string $stage, string $category, ?Throwable $error = null, ?Response $response = null, ?int $status = null, ?stdClass $shape = null, ?string $store = null): void
    {
        $data = ['run' => $run, 'stage' => $stage, 'category' => $category, 'http_status' => $response?->status() ?? $status];
        if ($response !== null) {
            $upload = $response->header('X-Goog-Upload-Status');
            $encoding = strtolower($response->header('Content-Encoding'));
            $data['upload_status'] = in_array($upload, ['', 'final', 'active'], true) ? ($upload === '' ? 'missing' : $upload) : 'other';
            $data['content_encoding'] = in_array($encoding, ['', 'identity'], true) ? ($encoding === '' ? 'missing' : $encoding) : 'other';
        }
        if ($error !== null) {
            $class = get_class($error);
            $data['exception_class'] = preg_match('/\\A[A-Za-z_][A-Za-z0-9_\\\\]*\\z/', $class) === 1 ? $class : 'Throwable';
            // cURL errno only, never handler URLs, certificates, messages or request objects.
            for ($cause = $error, $depth = 0; $cause !== null && $depth < 8; $cause = $cause->getPrevious(), $depth++) {
                if ($cause instanceof TransferException
                    && preg_match('/\AcURL error ([0-9]{1,3}):/', $cause->getMessage(), $match) === 1) {
                    $data['curl_errno'] = (int) $match[1];
                }
            }
        }
        if ($shape !== null) {
            $data['done'] = is_bool($shape->done ?? null) ? $shape->done : null;
            if (is_string($shape->name ?? null) && $store !== null) {
                $name = $shape->name;
                $data['operation_name_length'] = strlen($name);
                $data['operation_name_form'] = str_starts_with($name, $store.'/upload/operations/') ? 'same_store_upload'
                    : (str_starts_with($name, $store.'/operations/') ? 'same_store_operation' : 'other');
                $id = substr($name, strrpos($name, '/') === false ? 0 : strrpos($name, '/') + 1);
                $data['operation_id_length'] = strlen($id);
                $data['operation_id_ascii'] = preg_match('/\A[a-zA-Z0-9_-]+\z/', $id) === 1;
            }
            foreach (['name', 'done', 'error', 'response', 'metadata'] as $field) {
                $data['types'][$field] = property_exists($shape, $field) ? get_debug_type($shape->{$field}) : 'absent';
            }
            if (($shape->response ?? null) instanceof stdClass) {
                if ($store !== null) {
                    $name = $shape->response->documentName ?? null;
                    $data['document_name_valid'] = ResourceNames::document($name, $store);
                    $data['document_name_length'] = is_string($name) ? strlen($name) : null;
                    $data['document_name_form'] = is_string($name) && str_starts_with($name, $store.'/documents/') ? 'same_store_document'
                        : (is_string($name) && preg_match('/\A[a-z0-9-]{1,40}\z/', $name) === 1 ? 'bare_id' : 'other');
                    $data['parent_matches'] = ! property_exists($shape->response, 'parent') || $shape->response->parent === $store;
                }
                foreach (['documentName', 'parent'] as $field) {
                    $data['types']['response.'.$field] = property_exists($shape->response, $field) ? get_debug_type($shape->response->{$field}) : 'absent';
                }
            }
        }
        try {
            Log::warning('file_search_gateway_diagnostic', $data);
        } catch (Throwable) {
            try {
                error_log('SOTA_GATEWAY_DIAGNOSTIC '.json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE));
            } catch (Throwable) {
                // Never replace the original operational failure with a logging error.
            }
        }
    }
}
