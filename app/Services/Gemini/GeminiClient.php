<?php

namespace App\Services\Gemini;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ConnectTimeoutException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Exception\ResponseTimeoutException;
use GuzzleHttp\TransferStats;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class GeminiClient
{
    private const HOST = 'https://generativelanguage.googleapis.com';

    private bool $authorized = false;

    public function authorize(string $run, string $confirmation): void
    {
        $this->authorized = false;
        if (! config('gemini.allow_real') || ! Str::isUuid($run)
            || ! hash_equals($run, $confirmation) || ! is_string(config('gemini.api_key'))
            || config('gemini.api_key') === '') {
            throw new RuntimeException('Real Gemini requests are disabled or not explicitly authorized.');
        }
        $this->authorized = true;
    }

    /** @param array<string, mixed> $data */
    public function request(string $method, string $path, array $data = [], ?string $bytes = null, ?int $timeout = null): Response
    {
        if (! $this->authorized || ! config('gemini.allow_real')) {
            throw new RuntimeException('Real Gemini requests are disabled or not explicitly authorized.');
        }
        // No configurable host, redirects, arbitrary URLs, automatic retry or key in query strings.
        $parts = explode('?', $path, 2);
        $route = $parts[0];
        if (! in_array($method, ['GET', 'POST', 'DELETE'], true)
            || ! preg_match('~^/(?:v1/interactions(?:/[a-zA-Z0-9_-]{1,512}(?:/cancel)?)?|v1beta/(?:models(?:/[a-z0-9.-]+)?|fileSearchStores(?:/[a-z0-9-]+(?:/(?:documents(?:/[a-zA-Z0-9_-]+)?|(?:upload/)?operations/[a-zA-Z0-9_-]+))?)?)|upload/v1beta/fileSearchStores/[a-z0-9-]+:uploadToFileSearchStore)$~D', $route)
            || (isset($parts[1]) && (! str_starts_with($route, '/upload/')
                || ! preg_match('/^upload_id=[a-zA-Z0-9_.%=-]+(?:&upload_protocol=resumable)?$/D', $parts[1])))) {
            throw new RuntimeException('Unexpected Gemini endpoint; request blocked.');
        }
        if (str_starts_with($route, '/v1/interactions') && (
            ($route === '/v1/interactions' && $method !== 'POST')
            || (str_ends_with($route, '/cancel') && $method !== 'POST')
            || ($route !== '/v1/interactions' && ! str_ends_with($route, '/cancel') && ! in_array($method, ['GET', 'DELETE'], true)))) {
            throw new RuntimeException('Unexpected interaction method; request blocked.');
        }
        if ($method === 'DELETE' && preg_match('~^/v1beta/fileSearchStores/[a-z0-9-]+$~D', $route)
            && ($data['force'] ?? null) !== false) {
            throw new RuntimeException('Store deletion requires explicit force=false.');
        }
        $headers = [];
        if (isset($data['_headers']) && is_array($data['_headers'])) {
            $headers = $data['_headers'];
            unset($data['_headers']);
        }
        $allowed = ['X-Goog-Upload-Protocol', 'X-Goog-Upload-Command', 'X-Goog-Upload-Header-Content-Length',
            'X-Goog-Upload-Header-Content-Type', 'X-Goog-Upload-Offset'];
        if (array_diff(array_keys($headers), $allowed) !== []) {
            throw new RuntimeException('Unexpected upload headers; request blocked.');
        }
        $query = $data;
        if ($method === 'DELETE' && isset($query['force'])) {
            $query['force'] = $query['force'] ? 'true' : 'false';
        }
        $stats = [];
        try {
            $request = Http::withHeaders(['x-goog-api-key' => (string) config('gemini.api_key'), ...$headers])
                ->acceptJson()->connectTimeout(10)->timeout(max(1, min(45, $timeout ?? (int) config('gemini.timeout_seconds'))))
                ->withOptions(['on_stats' => static function (TransferStats $transfer) use (&$stats): void {
                    $error = $transfer->getHandlerErrorData();
                    if (is_int($error) && $error > 0) {
                        $stats['curl_errno'] = $error;
                    }
                    foreach (['total_time', 'namelookup_time', 'connect_time', 'appconnect_time', 'starttransfer_time', 'size_upload', 'size_download'] as $field) {
                        $value = $transfer->getHandlerStat($field);
                        if (is_int($value) || is_float($value)) {
                            $stats[$field] = $value;
                        }
                    }
                }])
                ->withOptions(['allow_redirects' => false, 'progress' => static function ($total, $downloaded): void {
                    if ($total > 2 * 1024 * 1024 || $downloaded > 2 * 1024 * 1024) {
                        throw new GeminiRequestException('Response exceeds probe limit.', ['kind' => 'response_size_limit']);
                    }
                }]);
            $response = $bytes === null
                ? $request->send($method, self::HOST.$path, [$method === 'GET' || $method === 'DELETE' ? 'query' : 'json' => $method === 'DELETE' ? $query : $data])
                : $request->withBody($bytes, 'application/pdf')->send($method, self::HOST.$path);
        } catch (Throwable $exception) {
            $typedKind = null;
            for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
                if ($cause instanceof GeminiRequestException) {
                    throw $cause;
                }
                $typedKind ??= match (true) {
                    $cause instanceof ConnectTimeoutException => 'connect_timeout',
                    $cause instanceof ResponseTimeoutException => 'response_timeout_after_headers',
                    $cause instanceof NetworkTimeoutException => 'timeout_before_headers',
                    $cause instanceof ConnectException => 'connection_failure',
                    default => null,
                };
            }
            $kind = $typedKind ?? match ($stats['curl_errno'] ?? null) {
                28 => 'timeout_phase_unknown',
                6 => 'dns_failure',
                7 => 'connection_failure',
                35, 60 => 'tls_failure',
                default => $exception instanceof ConnectionException ? 'transport_failure' : 'client_or_transport_failure',
            };
            throw new GeminiRequestException('Gemini transport failed; remote outcome may be unknown.', ['kind' => $kind, ...$stats]);
        }
        if (strlen($response->body()) > 2 * 1024 * 1024) {
            throw new GeminiRequestException('Gemini response exceeds the probe limit.', ['kind' => 'response_size_limit', ...$stats]);
        }
        if (! $response->successful() && ! (in_array($method, ['GET', 'DELETE'], true) && $response->status() === 404)) {
            throw new GeminiRequestException('Gemini HTTP '.$response->status().'; no automatic retry was made.', ['kind' => 'http_error', 'http_status' => $response->status(), ...$stats]);
        }

        return $response;
    }

    /** @return array<string, mixed> */
    public function json(Response $response): array
    {
        $json = $response->json();
        if (! $response->successful() || ! is_array($json) || ! is_object(json_decode($response->body()))) {
            throw new RuntimeException('Unexpected Gemini JSON response.');
        }

        return $json;
    }

    public function uploadPath(string $url): string
    {
        // Session URLs are capabilities: never persist them or forward credentials to another host.
        if (! str_starts_with($url, self::HOST.'/upload/v1beta/')) {
            throw new RuntimeException('Untrusted upload session URL.');
        }

        return substr($url, strlen(self::HOST));
    }
}
