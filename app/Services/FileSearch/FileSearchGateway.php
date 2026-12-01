<?php

namespace App\Services\FileSearch;

use App\Models\RunFileSearch;
use App\Services\Analysis\AnalysisConfiguration;
use App\Services\Operations\SupervisedTrialRuntime;
use Closure;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\NoSeekStream;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use stdClass;
use Throwable;

final class FileSearchGateway
{
    private const HOST = 'https://generativelanguage.googleapis.com';

    /** @var array<string, mixed> */
    private readonly array $profile;

    private readonly object $sessionIssuer;

    private ?int $lastHttpStatus = null;

    /** @param array<string, mixed>|null $profile Frozen indexing_profile from a validated v2 run. */
    public function __construct(#[\SensitiveParameter] ?array $profile = null, private readonly ?int $runId = null)
    {
        try {
            $configuration = AnalysisConfiguration::defaults(2);
            $configuration['indexing_profile'] = $profile ?? $configuration['indexing_profile'];
            $this->profile = AnalysisConfiguration::validate($configuration)['indexing_profile'];
        } catch (Throwable) {
            throw new FileSearchException(FileSearchFailure::Validation);
        }
        $this->sessionIssuer = new stdClass;
    }

    public function createStore(#[\SensitiveParameter] string $displayName): RemoteStore
    {
        $this->lastHttpStatus = null;
        $this->displayName($displayName);
        $data = $this->json($this->send('POST', '/v1beta/fileSearchStores', data: [
            'displayName' => $displayName, 'embeddingModel' => $this->profile['embedding_model'],
        ]), true);

        return $this->store($data, true);
    }

    public function getStore(#[\SensitiveParameter] string $store): RemoteStore
    {
        $this->lastHttpStatus = null;
        $this->require(ResourceNames::store($store));
        $data = $this->json($this->send('GET', '/v1beta/'.$store));
        $result = $this->store($data);
        $this->require($result->name === $store, FileSearchFailure::MalformedResponse);

        return $result;
    }

    /** @return RemotePage<RemoteStore> */
    public function listStores(int $pageSize = 20, #[\SensitiveParameter] ?string $pageToken = null): RemotePage
    {
        $this->lastHttpStatus = null;

        return $this->page($this->json($this->send('GET', '/v1beta/fileSearchStores', data: $this->pagination($pageSize, $pageToken))), 'fileSearchStores', $pageSize, $pageToken, fn ($row) => $this->store($row));
    }

    public function getDocument(#[\SensitiveParameter] string $store, #[\SensitiveParameter] string $document): RemoteDocument
    {
        $this->lastHttpStatus = null;
        $this->require(ResourceNames::document($document, $store));
        $result = $this->document($this->json($this->send('GET', '/v1beta/'.$document)), $store);
        $this->require($result->name === $document, FileSearchFailure::MalformedResponse);

        return $result;
    }

    /** @return RemotePage<RemoteDocument> */
    public function listDocuments(#[\SensitiveParameter] string $store, int $pageSize = 20, #[\SensitiveParameter] ?string $pageToken = null): RemotePage
    {
        $this->lastHttpStatus = null;
        $this->require(ResourceNames::store($store));

        return $this->page($this->json($this->send('GET', '/v1beta/'.$store.'/documents', data: $this->pagination($pageSize, $pageToken))), 'documents', $pageSize, $pageToken, fn ($row) => $this->document($row, $store));
    }

    public function startUpload(#[\SensitiveParameter] string $store, int $bytes, #[\SensitiveParameter] string $displayName): UploadSession
    {
        $this->lastHttpStatus = null;
        $this->require(ResourceNames::store($store));
        $this->size($bytes);
        $this->displayName($displayName);
        $response = $this->send('POST', '/upload/v1beta/'.$store.':uploadToFileSearchStore', data: [
            'displayName' => $displayName, 'mimeType' => 'application/pdf',
        ], headers: [
            'X-Goog-Upload-Protocol' => 'resumable', 'X-Goog-Upload-Command' => 'start',
            'X-Goog-Upload-Header-Content-Length' => (string) $bytes,
            'X-Goog-Upload-Header-Content-Type' => 'application/pdf',
        ]);
        $url = $response->header('X-Goog-Upload-URL');
        $this->require($this->trustedSession($url, $store), FileSearchFailure::MalformedResponse, true);

        return new UploadSession($url, $store, $bytes, $this->sessionIssuer);
    }

    /** @param resource $pdf Caller retains ownership; must be a verified local PDF at offset zero. */
    public function finishUpload(#[\SensitiveParameter] UploadSession $session, #[\SensitiveParameter] mixed $pdf): RemoteOperation
    {
        $this->lastHttpStatus = null;
        $this->enabled();
        $this->size($session->bytes);
        $this->require(is_resource($pdf) && get_resource_type($pdf) === 'stream');
        // Windows memory/temp streams omit blocked; these local streams block by nature.
        $metadata = array_replace(['blocked' => true], stream_get_meta_data($pdf));
        $this->require($metadata['seekable'] && $metadata['blocked']
            && in_array($metadata['stream_type'], ['STDIO', 'TEMP', 'MEMORY'], true)
            && (str_contains($metadata['mode'], 'r') || str_contains($metadata['mode'], '+')));
        $stat = fstat($pdf);
        $this->require($stat !== false && $stat['size'] === $session->bytes && ftell($pdf) === 0);
        $signature = fread($pdf, 5);
        $this->require(rewind($pdf) && $signature === '%PDF-');
        if (FileSearchTrial::requested()) {
            app(FileSearchTrial::class)->verifyPdf($this->runId, $pdf);
        }
        $url = $session->consume($this->sessionIssuer);
        $this->require($this->trustedSession($url, $session->store));
        // Unknown size prevents cURL from materializing small bodies. Content-Length is explicit.
        $body = FnStream::decorate(new NoSeekStream(Utils::streamFor($pdf)), ['getSize' => static fn () => null]);
        try {
            $response = $this->send('POST', substr($url, strlen(self::HOST)), headers: [
                'X-Goog-Upload-Command' => 'upload, finalize', 'X-Goog-Upload-Offset' => '0',
                'Content-Length' => (string) $session->bytes,
            ], body: $body);
            if ($response->header('X-Goog-Upload-Status') !== 'final') {
                GatewayDiagnostic::record($this->runId, 'finish_upload', 'upload_status', null, $response);
                throw new FileSearchException(FileSearchFailure::MalformedResponse, true, $response->status());
            }

            return $this->operation($this->json($response, true, operation: true), $session->store, uncertain: true);
        } finally {
            $body->detach();
        }
    }

    public function getOperation(#[\SensitiveParameter] string $store, #[\SensitiveParameter] string $operation): RemoteOperation
    {
        $this->lastHttpStatus = null;
        $this->require(ResourceNames::operation($operation, $store));

        return $this->operation($this->json($this->send('GET', '/v1beta/'.$operation), operation: true), $store, $operation);
    }

    public function deleteDocument(#[\SensitiveParameter] string $store, #[\SensitiveParameter] string $document): void
    {
        $this->lastHttpStatus = null;
        $this->require(ResourceNames::document($document, $store));
        $this->emptyDelete($this->send('DELETE', '/v1beta/'.$document, data: ['force' => 'true']));
    }

    public function deleteStore(#[\SensitiveParameter] string $store): void
    {
        $this->lastHttpStatus = null;
        $this->require(ResourceNames::store($store));
        $this->emptyDelete($this->send('DELETE', '/v1beta/'.$store, data: ['force' => 'false']));
    }

    private function enabled(): void
    {
        if (app()->environment('testing') && app(FileSearchTrial::class)->signed()) {
            // A fictitious signed approval only exercises fakes, with allow_real still false.
            app(FileSearchTrial::class)->assertSignedEnvironment();
        } else {
            $this->require(config('file_search.allow_real') === true, FileSearchFailure::Disabled);
        }
        if (! app()->environment('testing')) {
            FileSearchTrialAuthorization::assertRealEnvironment();
            $this->require(app(FileSearchTrial::class)->signed() && $this->runId !== null, FileSearchFailure::Disabled);
            app(FileSearchTrialWorker::class)->assertRun($this->runId);
        } else {
            $this->require(Http::preventingStrayRequests(), FileSearchFailure::Disabled);
        }
        $this->require(OperationalPolicy::validProjectKey(config('file_search.provider_project_key')));
        $key = app()->environment('testing') ? config('file_search.api_key') : app(SupervisedTrialRuntime::class)->apiKey();
        $this->require(is_string($key) && preg_match('/\A[\x21-\x7e]{8,256}\z/', $key) === 1);
    }

    /** @param array<string, mixed> $data
     * @param  array<string, string>  $headers
     */
    private function send(string $method, #[\SensitiveParameter] string $path, #[\SensitiveParameter] array $data = [], array $headers = [], #[\SensitiveParameter] ?StreamInterface $body = null): Response
    {
        $this->lastHttpStatus = null;
        $this->enabled();
        if (app()->environment('testing')) {
            $this->require(! Http::createPendingRequest()->isAllowedRequestUrl(self::HOST.$path), FileSearchFailure::Disabled);
        }
        if (FileSearchSimulation::documentsRequested()) {
            FileSearchSimulation::assertDocumentsEnabled();
        }
        $mutating = $method !== 'GET';
        $limit = $this->profile['limits']['max_response_bytes'];
        $runId = $this->runId;
        $policy = $this->runId === null ? null : RunFileSearch::query()->find($this->runId)?->execution_policy_snapshot;
        $trial = FileSearchTrial::requested() || FileSearchTrial::artifactExists()
            || ($policy !== null && OperationalPolicy::validate($policy) === FileSearchTrial::policy());
        if ($trial) {
            app(FileSearchTrial::class)->beforeTransport($this->runId, $method, $path, $this->profile, $data, $headers);
        }
        $response = null;
        $transportFailure = null;
        try {
            $request = Http::withHeaders(['x-goog-api-key' => app()->environment('testing') ? config('file_search.api_key') : app(SupervisedTrialRuntime::class)->apiKey(), 'Accept-Encoding' => 'identity', ...$headers])
                ->acceptJson()->connectTimeout($this->profile['limits']['connect_timeout_seconds'])
                ->timeout($this->profile['limits']['request_timeout_seconds'])
                ->withOptions([
                    'allow_redirects' => false, 'http_errors' => false, 'verify' => true,
                    'decode_content' => false, 'expect' => false, 'version' => '1.1',
                    // Prevent Guzzle's internal failed-rewind replay as well as connection reuse.
                    '_curl_retries' => 2,
                    'curl' => [CURLOPT_FRESH_CONNECT => true, CURLOPT_FORBID_REUSE => true],
                    'on_headers' => static function (ResponseInterface $response) use ($limit, $mutating, $runId): void {
                        $length = $response->getHeaderLine('Content-Length');
                        if ($length !== '' && (! ctype_digit($length) || (float) $length > $limit)) {
                            GatewayDiagnostic::record($runId, 'send', 'response_limit', status: $response->getStatusCode());
                            throw new FileSearchException(FileSearchFailure::ResponseLimit, $mutating);
                        }
                    },
                    'progress' => static function ($total, $downloaded) use ($limit, $mutating): void {
                        if ($total > $limit || $downloaded > $limit) {
                            throw new FileSearchException(FileSearchFailure::ResponseLimit, $mutating);
                        }
                    },
                ]);
            $response = $body === null
                ? $request->send($method, self::HOST.$path, [in_array($method, ['GET', 'DELETE'], true) ? 'query' : 'json' => $data])
                : $request->withBody($body, 'application/pdf')->send($method, self::HOST.$path);
            $this->lastHttpStatus = $response->status();
        } catch (Throwable $exception) {
            $transportFailure = $exception;
            GatewayDiagnostic::record($this->runId, 'send', 'transport', $exception);
            for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
                if ($cause instanceof FileSearchException) {
                    GatewayDiagnostic::record($this->runId, 'send', $cause->failure->value, $cause);
                    throw new FileSearchException($cause->failure, $mutating);
                }
            }
            throw new FileSearchException(FileSearchFailure::Transport, $mutating);
        } finally {
            if ($trial && $this->runId !== null) {
                try {
                    app(FileSearchTrial::class)->responseEnded($this->runId);
                } catch (Throwable $exception) {
                    GatewayDiagnostic::record($this->runId, 'send', 'response_ended', $exception, $response);
                    if ($transportFailure === null) {
                        throw new FileSearchException(FileSearchFailure::Transport, $mutating, $response?->status());
                    }
                    // A secondary journal failure must not replace the original transport failure.
                }
            }
        }
        $this->require(strlen($response->body()) <= $limit, FileSearchFailure::ResponseLimit, $mutating);
        if (! in_array(strtolower($response->header('Content-Encoding')), ['', 'identity'], true)) {
            GatewayDiagnostic::record($this->runId, 'send', 'response_encoding', null, $response);
            throw new FileSearchException(FileSearchFailure::MalformedResponse, $mutating, $response->status());
        }
        if (! $response->successful()) {
            $status = $response->status();
            $providerStatus = $response->json('error.status');
            $providerStatus = in_array($providerStatus, ['RESOURCE_EXHAUSTED', 'UNAUTHENTICATED', 'PERMISSION_DENIED', 'INVALID_ARGUMENT', 'NOT_FOUND', 'FAILED_PRECONDITION', 'INTERNAL', 'UNAVAILABLE', 'DEADLINE_EXCEEDED', 'UNKNOWN'], true) ? $providerStatus : null;
            $failure = match (true) {
                $status === 429 || $providerStatus === 'RESOURCE_EXHAUSTED' => FileSearchFailure::Quota,
                in_array($status, [401, 403], true) => FileSearchFailure::Authentication,
                default => FileSearchFailure::Http,
            };
            $retry = $response->header('Retry-After');
            $retry = ctype_digit($retry) && (float) $retry <= 86400 ? (int) $retry : null;
            GatewayDiagnostic::record($this->runId, 'send', 'http', null, $response);
            throw new FileSearchException($failure, $mutating && ($status >= 500 || $status === 408 || $status < 400), $status, $providerStatus, $retry);
        }

        return $response;
    }

    /** @phpstan-assert true $valid */
    private function require(bool $valid, FileSearchFailure $failure = FileSearchFailure::Validation, bool $uncertain = false): void
    {
        if (! $valid) {
            GatewayDiagnostic::record($this->runId, 'validation', $failure->value, status: $this->lastHttpStatus);
            throw new FileSearchException($failure, $uncertain, $this->lastHttpStatus);
        }
    }

    private function displayName(#[\SensitiveParameter] string $name): void
    {
        $this->require(mb_check_encoding($name, 'UTF-8') && mb_strlen($name) >= 1 && mb_strlen($name) <= 512 && preg_match('/[\x00-\x1f\x7f]/', $name) === 0);
    }

    private function size(int $bytes): void
    {
        $this->require($bytes >= 5 && $bytes <= (int) config('documents.max_file_size_kb') * 1024 && $bytes <= 10 * 1024 * 1024);
    }

    private function trustedSession(#[\SensitiveParameter] string $url, string $store): bool
    {
        if (strlen($url) > 4096 || ! ResourceNames::store($store)) {
            return false;
        }
        $prefix = self::HOST.'/upload/v1beta/'.$store.':uploadToFileSearchStore?';
        if (! str_starts_with($url, $prefix)) {
            return false;
        }
        $query = [];
        foreach (explode('&', substr($url, strlen($prefix))) as $part) {
            $pair = explode('=', $part, 2);
            if (count($pair) !== 2 || isset($query[$pair[0]])) {
                return false;
            }
            $query[$pair[0]] = $pair[1];
        }

        return array_diff(array_keys($query), ['upload_id', 'upload_protocol']) === []
            && isset($query['upload_id']) && strlen($query['upload_id']) <= 2048
            && preg_match('/\A(?:[a-zA-Z0-9._~+=-]|%[a-fA-F0-9]{2})+\z/', $query['upload_id']) === 1
            && preg_match('~\A[a-zA-Z0-9._\~+/=-]+\z~', rawurldecode($query['upload_id'])) === 1
            && (! isset($query['upload_protocol']) || $query['upload_protocol'] === 'resumable');
    }

    private function json(#[\SensitiveParameter] Response $response, bool $uncertain = false, bool $operation = false): stdClass
    {
        $data = json_decode($response->body(), false, 64);
        if (! ($data instanceof stdClass) || (! $operation && property_exists($data, 'error'))) {
            GatewayDiagnostic::record($this->runId, 'json', json_last_error() === JSON_ERROR_UTF8 ? 'json_encoding' : (json_last_error() === JSON_ERROR_NONE ? 'json_shape' : 'json_invalid'), null, $response);
            throw new FileSearchException(FileSearchFailure::MalformedResponse, $uncertain, $response->status());
        }

        return $data;
    }

    private function store(#[\SensitiveParameter] mixed $data, bool $uncertain = false): RemoteStore
    {
        $this->require($data instanceof stdClass && ResourceNames::store($data->name ?? null), FileSearchFailure::MalformedResponse, $uncertain);

        return new RemoteStore($data->name);
    }

    private function document(#[\SensitiveParameter] mixed $data, string $store): RemoteDocument
    {
        $this->require($data instanceof stdClass && ResourceNames::document($data->name ?? null, $store), FileSearchFailure::MalformedResponse);
        $state = property_exists($data, 'state') ? $data->state : 'STATE_UNSPECIFIED';
        $this->require(in_array($state, ['STATE_UNSPECIFIED', 'STATE_PENDING', 'STATE_ACTIVE', 'STATE_FAILED'], true), FileSearchFailure::MalformedResponse);

        return new RemoteDocument($data->name, $state);
    }

    private function operation(#[\SensitiveParameter] stdClass $data, string $store, ?string $expected = null, bool $uncertain = false): RemoteOperation
    {
        $donePresent = property_exists($data, 'done');
        $done = $donePresent ? $data->done : false;
        // Types only: never persist arbitrary response keys or values.
        GatewayDiagnostic::record($this->runId, 'operation', ResourceNames::operation($data->name ?? null, $store) && ($expected === null || $expected === $data->name) ? 'operation_shape' : 'operation_name', status: $this->lastHttpStatus, shape: $data, store: $store);
        $this->require(ResourceNames::operation($data->name ?? null, $store) && ($expected === null || $expected === $data->name)
            && is_bool($done), FileSearchFailure::MalformedResponse, $uncertain);
        $error = property_exists($data, 'error');
        $response = property_exists($data, 'response');
        // Observed upload variant: retain identity without claiming completion.
        // Explicit null/false and ordinary operation routes get no exception.
        $provisional = ! $donePresent && ! $error && $response
            && str_starts_with($data->name, $store.'/upload/operations/')
            && $data->response instanceof stdClass && ($data->response->parent ?? null) === $store;
        $this->require((! $done && ! $error && ! $response) || ($done && ($error xor $response)) || $provisional, FileSearchFailure::MalformedResponse, $uncertain);
        $document = null;
        $errorCode = null;
        if ($error) {
            $errorCode = $data->error instanceof stdClass ? ($data->error->code ?? null) : null;
            $this->require(is_int($errorCode) && $errorCode >= 1 && $errorCode <= 16, FileSearchFailure::MalformedResponse, $uncertain);
        }
        if ($response) {
            $result = $data->response;
            $this->require($result instanceof stdClass && ResourceNames::document($result->documentName ?? null, $store)
                && (! property_exists($result, 'parent') || $result->parent === $store), FileSearchFailure::MalformedResponse, $uncertain);
            $document = $result->documentName;
        }

        return new RemoteOperation($data->name, $done, $document, $errorCode, $donePresent);
    }

    /** @return array<string, int|string> */
    private function pagination(int $size, #[\SensitiveParameter] ?string $token): array
    {
        $this->require($size >= 1 && $size <= 20 && $this->token($token));

        return $token === null ? ['pageSize' => $size] : ['pageSize' => $size, 'pageToken' => $token];
    }

    private function token(mixed $token): bool
    {
        return $token === null || (is_string($token) && strlen($token) >= 1 && strlen($token) <= 4096 && preg_match('/[\x00-\x20\x7f-\xff]/', $token) === 0);
    }

    /** @template T of RemoteStore|RemoteDocument
     * @param  Closure(mixed): T  $map
     * @return RemotePage<T>
     */
    private function page(#[\SensitiveParameter] stdClass $data, string $key, int $size, #[\SensitiveParameter] ?string $previous, Closure $map): RemotePage
    {
        $rows = property_exists($data, $key) ? $data->{$key} : [];
        $next = $data->nextPageToken ?? null;
        $this->require(is_array($rows) && count($rows) <= $size && $this->token($next) && ($next === null || $next !== $previous), FileSearchFailure::MalformedResponse);
        $items = [];
        $names = [];
        foreach ($rows as $row) {
            $item = $map($row);
            $this->require(! in_array($item->name, $names, true), FileSearchFailure::MalformedResponse);
            $names[] = $item->name;
            $items[] = $item;
        }

        return new RemotePage($items, $next);
    }

    private function emptyDelete(#[\SensitiveParameter] Response $response): void
    {
        $data = $this->json($response, true);
        $this->require(get_object_vars($data) === [], FileSearchFailure::MalformedResponse, true);
    }
}
