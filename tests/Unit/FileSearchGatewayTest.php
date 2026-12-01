<?php

use App\Services\FileSearch\FileSearchException;
use App\Services\FileSearch\FileSearchFailure;
use App\Services\FileSearch\FileSearchGateway;
use App\Services\FileSearch\RemoteOperation;
use App\Services\FileSearch\UploadSession;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Support\PdfFixtureFactory;
use Tests\TestCase;

pest()->extend(TestCase::class);

beforeEach(function () {
    config(['file_search.allow_real' => true, 'file_search.api_key' => 'synthetic-gateway-secret']);
    config(['file_search.provider_project_key' => 'projects/123456789012']);
    Http::preventStrayRequests();
});

function f23bFailure(Closure $action, FileSearchFailure $failure, bool $uncertain = false): FileSearchException
{
    try {
        $action();
    } catch (FileSearchException $exception) {
        expect($exception->failure)->toBe($failure)->and($exception->outcomeUncertain)->toBe($uncertain)
            ->and($exception->getPrevious())->toBeNull();

        return $exception;
    }
    test()->fail('Expected a sanitized File Search failure.');
}

function f23bUrl(string $store = 'fileSearchStores/own'): string
{
    return 'https://generativelanguage.googleapis.com/upload/v1beta/'.$store.':uploadToFileSearchStore?upload_id=synthetic-capability&upload_protocol=resumable';
}

/** @return resource */
function f23bPdf(): mixed
{
    $stream = fopen('php://temp', 'w+b');
    fwrite($stream, PdfFixtureFactory::make('text'));
    rewind($stream);

    return $stream;
}

test('gateway is disabled by default independently of the experimental switch', function () {
    config(['file_search.allow_real' => false, 'gemini.allow_real' => true]);
    Http::fake();
    f23bFailure(fn () => app(FileSearchGateway::class)->createStore('local-correlation'), FileSearchFailure::Disabled);
    Http::assertNothingSent();
});

test('gateway validates configuration credentials and inputs before HTTP', function (string $case) {
    Http::fake();
    $gateway = new FileSearchGateway;
    $call = match ($case) {
        'key' => function () use ($gateway) {
            config(['file_search.api_key' => "synthetic\r\nheader"]);
            $gateway->getStore('fileSearchStores/own');
        },
        'profile' => fn () => new FileSearchGateway(['version' => 8]),
        'store' => fn () => $gateway->getStore('https://example.invalid/fileSearchStores/own'),
        'document' => fn () => $gateway->getDocument('fileSearchStores/own', 'fileSearchStores/other/documents/doc'),
        'operation' => fn () => $gateway->getOperation('fileSearchStores/own', 'operations/op'),
        'name' => fn () => $gateway->createStore("unsafe\nname"),
        'long-name' => fn () => $gateway->createStore(str_repeat('x', 513)),
        'size' => fn () => $gateway->startUpload('fileSearchStores/own', 10485761, 'local-document'),
        'page-size' => fn () => $gateway->listStores(21),
        'page-token' => fn () => $gateway->listStores(20, "unsafe\r\nvalue"),
    };
    f23bFailure($call, FileSearchFailure::Validation);
    Http::assertNothingSent();
})->with(['key', 'profile', 'store', 'document', 'operation', 'name', 'long-name', 'size', 'page-size', 'page-token']);

test('store methods use only fixed routes profile and authenticated headers', function () {
    $gateway = new FileSearchGateway;
    Http::fake(function (Request $request, array $options) {
        expect($request->header('x-goog-api-key'))->toBe(['synthetic-gateway-secret'])
            ->and($request->url())->not->toContain('synthetic-gateway-secret')
            ->and($options['allow_redirects'])->toBeFalse()->and($options['verify'])->toBeTrue()
            ->and($options['timeout'])->toBe(45)->and($options['connect_timeout'])->toBe(10)
            ->and($options['_curl_retries'])->toBe(2)->and($options['expect'])->toBeFalse();
        if ($request->method() === 'POST') {
            expect($request->data())->toBe(['displayName' => 'run-correlation', 'embeddingModel' => 'models/gemini-embedding-2']);
        }

        return Http::response(['name' => 'fileSearchStores/own', 'unneededPrivateField' => 'discard']);
    });
    expect($gateway->createStore('run-correlation')->name)->toBe('fileSearchStores/own')
        ->and($gateway->getStore('fileSearchStores/own')->name)->toBe('fileSearchStores/own');
    Http::assertSentCount(2);
});

test('document responses preserve only identity and provider state', function (bool $omittedState) {
    $name = 'fileSearchStores/own/documents/doc';
    Http::fake(['*' => Http::response(['name' => $name, ...($omittedState ? [] : ['state' => 'STATE_ACTIVE']), 'text' => 'never returned'])]);
    $document = (new FileSearchGateway)->getDocument('fileSearchStores/own', $name);
    expect($document->name)->toBe($name)->and($document->providerState)->toBe($omittedState ? 'STATE_UNSPECIFIED' : 'STATE_ACTIVE')
        ->and(get_object_vars($document))->toHaveCount(2);
})->with([true, false]);

test('list methods return one validated page and encode opaque tokens without fetching automatically', function (bool $documents) {
    $key = $documents ? 'documents' : 'fileSearchStores';
    $name = 'fileSearchStores/own'.($documents ? '/documents/doc' : '');
    Http::fakeSequence()->push([$key => [['name' => $name]], 'nextPageToken' => 'opaque+/=&token'])->push('{}');
    $gateway = new FileSearchGateway;
    $first = $documents ? $gateway->listDocuments('fileSearchStores/own', 2) : $gateway->listStores(2);
    expect($first->items[0]->name)->toBe($name)->and($first->nextPageToken)->toBe('opaque+/=&token');
    Http::assertSentCount(1);
    $second = $documents ? $gateway->listDocuments('fileSearchStores/own', 2, $first->nextPageToken) : $gateway->listStores(2, $first->nextPageToken);
    expect($second->items)->toBe([])->and($second->nextPageToken)->toBeNull();
    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'pageToken=opaque%2B%2F%3D%26token'));
})->with([true, false]);

test('malformed lists cannot look like a complete valid inventory', function (mixed $payload, ?string $token) {
    Http::fake(['*' => Http::response($payload)]);
    f23bFailure(fn () => (new FileSearchGateway)->listDocuments('fileSearchStores/own', 1, $token), FileSearchFailure::MalformedResponse);
})->with([
    'root array' => [[], null],
    'null list' => [['documents' => null], null],
    'object list' => [['documents' => (object) []], null],
    'foreign document' => [['documents' => [['name' => 'fileSearchStores/other/documents/doc']]], null],
    'too many' => [['documents' => [['name' => 'fileSearchStores/own/documents/one'], ['name' => 'fileSearchStores/own/documents/two']]], null],
    'invalid state' => [['documents' => [['name' => 'fileSearchStores/own/documents/one', 'state' => 'FAKE_ACTIVE']]], null],
    'bad token' => [['nextPageToken' => ['bad']], null],
    'empty token' => [['nextPageToken' => ''], null],
    'repeated token' => [['nextPageToken' => 'same'], 'same'],
]);

test('duplicate store or document identities within a page are rejected', function (bool $documents) {
    $name = 'fileSearchStores/own'.($documents ? '/documents/doc' : '');
    Http::fake(['*' => Http::response([($documents ? 'documents' : 'fileSearchStores') => [['name' => $name], ['name' => $name]]])]);
    $gateway = new FileSearchGateway;
    f23bFailure(fn () => $documents ? $gateway->listDocuments('fileSearchStores/own') : $gateway->listStores(), FileSearchFailure::MalformedResponse);
})->with([true, false]);

test('normal and upload operations retain their exact polling routes and terminal results', function (string $segment, string $state) {
    $name = 'fileSearchStores/own/'.$segment.'/op';
    $payload = ['name' => $name, ...match ($state) {
        'pending' => [],
        'success' => ['done' => true, 'response' => ['parent' => 'fileSearchStores/own', 'documentName' => 'fileSearchStores/own/documents/doc']],
        'failed' => ['done' => true, 'error' => ['code' => 8, 'message' => 'secret discarded', 'details' => ['private']]],
    }];
    Http::fake(['*' => Http::response($payload)]);
    $operation = (new FileSearchGateway)->getOperation('fileSearchStores/own', $name);
    expect($operation->done)->toBe($state !== 'pending')->and($operation->errorCode)->toBe($state === 'failed' ? 8 : null)
        ->and($operation->documentName)->toBe($state === 'success' ? 'fileSearchStores/own/documents/doc' : null)
        ->and(json_encode($operation))->not->toContain('secret', 'private');
    Http::assertSent(fn (Request $request) => $request->url() === 'https://generativelanguage.googleapis.com/v1beta/'.$name);
})->with(['operations', 'upload/operations'])->with(['pending', 'success', 'failed']);

test('malformed or conflicting operations are rejected', function (array $changes) {
    $name = 'fileSearchStores/own/upload/operations/op';
    Http::fake(['*' => Http::response(array_replace(['name' => $name], $changes))]);
    f23bFailure(fn () => (new FileSearchGateway)->getOperation('fileSearchStores/own', $name), FileSearchFailure::MalformedResponse);
})->with([
    [['name' => 'fileSearchStores/other/upload/operations/op']],
    [['name' => 'fileSearchStores/own/operations/op']],
    [['done' => 'true']], [['done' => true]], [['done' => false, 'response' => (object) []]],
    [['done' => true, 'error' => ['code' => 8], 'response' => (object) []]],
    [['done' => true, 'error' => ['code' => 0]]], [['done' => true, 'error' => ['code' => '8']]],
    [['done' => true, 'response' => ['documentName' => 'fileSearchStores/other/documents/doc']]],
    [['done' => true, 'response' => ['parent' => 'fileSearchStores/other', 'documentName' => 'fileSearchStores/own/documents/doc']]],
]);

test('upload starts with documented headers then sends a bounded nonseekable PDF stream exactly once', function () {
    $pdf = f23bPdf();
    $size = fstat($pdf)['size'];
    $gateway = new FileSearchGateway;
    $calls = 0;
    Http::fake(function (Request $request) use (&$calls, $size) {
        $calls++;
        if ($calls === 1) {
            expect($request->method())->toBe('POST')->and($request->header('X-Goog-Upload-Protocol'))->toBe(['resumable'])
                ->and($request->header('X-Goog-Upload-Header-Content-Length'))->toBe([(string) $size])
                ->and($request->data())->toBe(['displayName' => 'document-correlation', 'mimeType' => 'application/pdf'])
                ->and($request->data())->not->toHaveKeys(['chunkingConfig', 'file', 'background', 'store']);

            return Http::response('', 200, ['X-Goog-Upload-URL' => f23bUrl()]);
        }
        $body = $request->toPsrRequest()->getBody();
        expect($request->url())->toBe(f23bUrl())->and($request->header('X-Goog-Upload-Command'))->toBe(['upload, finalize'])
            ->and($request->header('X-Goog-Upload-Offset'))->toBe(['0'])->and($request->header('Content-Length'))->toBe([(string) $size])
            ->and($body->getSize())->toBeNull()->and($body->isSeekable())->toBeFalse()->and($body->read(5))->toBe('%PDF-');

        return Http::response(['name' => 'fileSearchStores/own/upload/operations/op'], 200, ['X-Goog-Upload-Status' => 'final']);
    });
    try {
        $session = $gateway->startUpload('fileSearchStores/own', $size, 'document-correlation');
        expect(json_encode($session))->not->toContain('synthetic-capability')
            ->and(print_r($session, true))->not->toContain('synthetic-capability');
        expect(fn () => serialize($session))->toThrow(FileSearchException::class);
        expect(fn () => clone $session)->toThrow(FileSearchException::class);
        $operation = $gateway->finishUpload($session, $pdf);
        expect($operation)->toBeInstanceOf(RemoteOperation::class)->and($operation->done)->toBeFalse()->and(is_resource($pdf))->toBeTrue();
        rewind($pdf);
        f23bFailure(fn () => $gateway->finishUpload($session, $pdf), FileSearchFailure::Validation);
        expect($calls)->toBe(2);
    } finally {
        fclose($pdf);
    }
});

test('session validation blocks SSRF query injection and binding changes without exposing the capability', function (string $url) {
    Http::fake(['*' => Http::response('', 200, ['X-Goog-Upload-URL' => $url])]);
    $exception = f23bFailure(fn () => (new FileSearchGateway)->startUpload('fileSearchStores/own', 100, 'document-correlation'), FileSearchFailure::MalformedResponse, true);
    expect((string) $exception)->not->toContain('synthetic-capability');
    Http::assertSentCount(1);
})->with([
    '', 'http://generativelanguage.googleapis.com/upload/v1beta/fileSearchStores/own:uploadToFileSearchStore?upload_id=synthetic-capability',
    'https://generativelanguage.googleapis.com.evil.invalid/upload/v1beta/fileSearchStores/own:uploadToFileSearchStore?upload_id=synthetic-capability',
    'https://generativelanguage.googleapis.com@evil.invalid/upload/v1beta/fileSearchStores/own:uploadToFileSearchStore?upload_id=synthetic-capability',
    'https://generativelanguage.googleapis.com:443/upload/v1beta/fileSearchStores/own:uploadToFileSearchStore?upload_id=synthetic-capability',
    'https://127.0.0.1/upload/v1beta/fileSearchStores/own:uploadToFileSearchStore?upload_id=synthetic-capability',
    f23bUrl('fileSearchStores/other'), f23bUrl().'#fragment', f23bUrl().'&key=secret', f23bUrl().'&upload_id=duplicate',
    str_replace('synthetic-capability', '%0d%0aheader', f23bUrl()),
    str_replace('synthetic-capability', '%252f', f23bUrl()),
    str_replace('synthetic-capability', '%GG', f23bUrl()),
]);

test('only the issuing gateway may consume a session and invalid streams never send bytes', function () {
    Http::fake(['*' => Http::response('', 200, ['X-Goog-Upload-URL' => f23bUrl()])]);
    $gateway = new FileSearchGateway;
    $pdf = f23bPdf();
    try {
        $size = fstat($pdf)['size'];
        $session = $gateway->startUpload('fileSearchStores/own', $size, 'local-document');
        f23bFailure(fn () => (new FileSearchGateway)->finishUpload($session, $pdf), FileSearchFailure::Validation);
        fseek($pdf, 1);
        f23bFailure(fn () => $gateway->finishUpload($session, $pdf), FileSearchFailure::Validation);
        f23bFailure(fn () => $gateway->finishUpload($session, 'not-a-stream'), FileSearchFailure::Validation);
        rewind($pdf);
        $forged = new UploadSession(f23bUrl(), 'fileSearchStores/own', $size, new stdClass);
        f23bFailure(fn () => $gateway->finishUpload($forged, $pdf), FileSearchFailure::Validation);
        Http::assertSentCount(1);
    } finally {
        fclose($pdf);
    }
});

test('errors retain only safe classifications status and bounded retry guidance', function (int $status, string $provider, FileSearchFailure $kind, bool $uncertain) {
    Log::spy();
    Http::fake(['*' => Http::response(['error' => ['status' => $provider, 'message' => 'synthetic-gateway-secret private response']], $status, ['Retry-After' => '30'])]);
    $exception = f23bFailure(fn () => (new FileSearchGateway)->createStore('run-correlation'), $kind, $uncertain);
    expect($exception->httpStatus)->toBe($status)->and($exception->retryAfterSeconds)->toBe(30)
        ->and((string) $exception)->not->toContain('synthetic-gateway-secret', 'private response');
    Log::shouldNotHaveReceived('error');
    Log::shouldHaveReceived('warning')->once()->withArgs(function ($label, $data) use ($status) {
        expect($label)->toBe('file_search_gateway_diagnostic')
            ->and(array_keys($data))->toBe(['run', 'stage', 'category', 'http_status', 'upload_status', 'content_encoding'])
            ->and($data['stage'])->toBe('send')->and($data['category'])->toBe('http')->and($data['http_status'])->toBe($status)
            ->and(json_encode($data))->not->toContain('synthetic-gateway-secret', 'private response');

        return true;
    });
    Http::assertSentCount(1);
})->with([
    [401, 'UNAUTHENTICATED', FileSearchFailure::Authentication, false],
    [403, 'PERMISSION_DENIED', FileSearchFailure::Authentication, false],
    [429, 'RESOURCE_EXHAUSTED', FileSearchFailure::Quota, false],
    [503, 'RESOURCE_EXHAUSTED', FileSearchFailure::Quota, true],
    [400, 'INVALID_ARGUMENT', FileSearchFailure::Http, false],
    [404, 'NOT_FOUND', FileSearchFailure::Http, false],
    [408, 'DEADLINE_EXCEEDED', FileSearchFailure::Http, true],
    [503, 'UNAVAILABLE', FileSearchFailure::Http, true],
]);

test('mutations are never retried after transport loss and consumed sessions cannot be resent', function (string $mutation) {
    $gateway = new FileSearchGateway;
    $pdf = f23bPdf();
    $calls = 0;
    try {
        Http::fake(function (Request $request) use (&$calls, $mutation) {
            $calls++;
            if ($request->hasHeader('X-Goog-Upload-Protocol') && $mutation !== 'start') {
                return Http::response('', 200, ['X-Goog-Upload-URL' => f23bUrl()]);
            }
            throw new ConnectionException('secret URL synthetic-capability synthetic-gateway-secret');
        });
        $session = $mutation === 'finish' ? $gateway->startUpload('fileSearchStores/own', fstat($pdf)['size'], 'local-document') : null;
        $call = match ($mutation) {
            'create' => fn () => $gateway->createStore('run-correlation'),
            'start' => fn () => $gateway->startUpload('fileSearchStores/own', 100, 'local-document'),
            'finish' => fn () => $gateway->finishUpload($session, $pdf),
            'delete-store' => fn () => $gateway->deleteStore('fileSearchStores/own'),
            'delete-document' => fn () => $gateway->deleteDocument('fileSearchStores/own', 'fileSearchStores/own/documents/doc'),
        };
        $exception = f23bFailure($call, FileSearchFailure::Transport, true);
        expect((string) $exception)->not->toContain('synthetic-capability', 'synthetic-gateway-secret')
            ->and($calls)->toBe($mutation === 'finish' ? 2 : 1);
        if ($session !== null) {
            f23bFailure(fn () => $gateway->finishUpload($session, $pdf), FileSearchFailure::Validation);
            expect($calls)->toBe(2);
        }
    } finally {
        fclose($pdf);
    }
})->with(['create', 'start', 'finish', 'delete-store', 'delete-document']);

test('read transport loss reports no mutation uncertainty', function () {
    Http::fake(fn () => throw new ConnectionException('secret'));
    f23bFailure(fn () => (new FileSearchGateway)->getStore('fileSearchStores/own'), FileSearchFailure::Transport);
});

test('redirects and bad successful mutation responses are uncertain and never followed', function (mixed $body, int $status, array $headers) {
    Http::fake(['*' => Http::response($body, $status, $headers)]);
    $failure = $status === 302 ? FileSearchFailure::Http : FileSearchFailure::MalformedResponse;
    f23bFailure(fn () => (new FileSearchGateway)->createStore('run-correlation'), $failure, true);
    Http::assertSentCount(1);
})->with([
    ['', 302, ['Location' => 'https://evil.invalid/collect']],
    ['invalid JSON synthetic-gateway-secret', 200, []],
    [[], 200, []],
    [['name' => 'fileSearchStores/UPPER'], 200, []],
    [['error' => ['message' => 'secret']], 200, []],
]);

test('response byte limits apply after transfer and through both transport callbacks', function (string $mode) {
    $gateway = new FileSearchGateway(array_replace_recursive(config('file_search.profile'), ['limits' => ['max_response_bytes' => 1024]]));
    Http::fake(function (Request $request, array $options) use ($mode) {
        if ($mode === 'headers') {
            $options['on_headers'](new PsrResponse(200, ['Content-Length' => '1025']));
        }
        if ($mode === 'progress') {
            $options['progress'](0, 1025);
        }

        return Http::response(str_repeat('x', 1025));
    });
    f23bFailure(fn () => $gateway->createStore('run-correlation'), FileSearchFailure::ResponseLimit, true);
})->with(['body', 'headers', 'progress']);

test('delete methods are explicit single requests with safe force choices and require empty acknowledgement', function () {
    Http::fake(['*' => Http::response('{}')]);
    $gateway = new FileSearchGateway;
    $gateway->deleteDocument('fileSearchStores/own', 'fileSearchStores/own/documents/doc');
    $gateway->deleteStore('fileSearchStores/own');
    Http::assertSentCount(2);
    Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/documents/doc?force=true'));
    Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/own?force=false'));
});

test('successful DELETE does not trigger GET or accept malformed acknowledgement', function () {
    Http::fake(['*' => Http::response(['unexpected' => true])]);
    f23bFailure(fn () => (new FileSearchGateway)->deleteStore('fileSearchStores/own'), FileSearchFailure::MalformedResponse, true);
    Http::assertSentCount(1);
});

test('incomplete finalization remains uncertain and the session cannot be used again', function (mixed $payload, array $headers) {
    $gateway = new FileSearchGateway;
    $pdf = f23bPdf();
    $calls = 0;
    Http::fake(function (Request $request) use ($payload, $headers, &$calls) {
        $calls++;

        return $request->hasHeader('X-Goog-Upload-Protocol')
            ? Http::response('', 200, ['X-Goog-Upload-URL' => f23bUrl()])
            : Http::response($payload, 200, $headers);
    });
    try {
        $session = $gateway->startUpload('fileSearchStores/own', fstat($pdf)['size'], 'local-document');
        f23bFailure(fn () => $gateway->finishUpload($session, $pdf), FileSearchFailure::MalformedResponse, true);
        rewind($pdf);
        f23bFailure(fn () => $gateway->finishUpload($session, $pdf), FileSearchFailure::Validation);
        expect($calls)->toBe(2);
    } finally {
        fclose($pdf);
    }
})->with([
    'missing final header' => [['name' => 'fileSearchStores/own/upload/operations/op'], []],
    'still active' => [['name' => 'fileSearchStores/own/upload/operations/op'], ['X-Goog-Upload-Status' => 'active']],
    'missing ID' => ['{}', ['X-Goog-Upload-Status' => 'final']],
    'foreign ID' => [['name' => 'fileSearchStores/other/upload/operations/op'], ['X-Goog-Upload-Status' => 'final']],
    'foreign document' => [['name' => 'fileSearchStores/own/upload/operations/op', 'done' => true, 'response' => ['documentName' => 'fileSearchStores/other/documents/doc']], ['X-Goog-Upload-Status' => 'final']],
]);

test('a finalized upload may return an already completed operation without polling', function () {
    $gateway = new FileSearchGateway;
    $pdf = f23bPdf();
    Http::fake(fn (Request $r) => $r->hasHeader('X-Goog-Upload-Protocol')
        ? Http::response('', 200, ['X-Goog-Upload-URL' => str_replace('synthetic-capability', 'opaque%2Fid%3D', f23bUrl())])
        : Http::response(['name' => 'fileSearchStores/own/upload/operations/op', 'done' => true,
            'response' => ['documentName' => 'fileSearchStores/own/documents/doc']], 200, ['X-Goog-Upload-Status' => 'final']));
    try {
        $session = $gateway->startUpload('fileSearchStores/own', fstat($pdf)['size'], 'local-document');
        expect($gateway->finishUpload($session, $pdf)->documentName)->toBe('fileSearchStores/own/documents/doc');
        Http::assertSentCount(2);
    } finally {
        fclose($pdf);
    }
});

test('incorrect PDF bytes and changed size are rejected before consuming a valid session', function () {
    $gateway = new FileSearchGateway;
    $pdf = f23bPdf();
    Http::fake(['*' => Http::response('', 200, ['X-Goog-Upload-URL' => f23bUrl()])]);
    try {
        $session = $gateway->startUpload('fileSearchStores/own', fstat($pdf)['size'], 'local-document');
        fwrite($pdf, 'WRONG');
        rewind($pdf);
        f23bFailure(fn () => $gateway->finishUpload($session, $pdf), FileSearchFailure::Validation);
        fwrite($pdf, '%PDF-');
        fseek($pdf, 0, SEEK_END);
        fwrite($pdf, 'changed');
        rewind($pdf);
        f23bFailure(fn () => $gateway->finishUpload($session, $pdf), FileSearchFailure::Validation);
        Http::assertSentCount(1);
    } finally {
        fclose($pdf);
    }
});

test('unexpected GET identities are rejected rather than replacing the requested resource', function () {
    Http::fake(['*' => Http::response(['name' => 'fileSearchStores/other'])]);
    f23bFailure(fn () => (new FileSearchGateway)->getStore('fileSearchStores/own'), FileSearchFailure::MalformedResponse);
});

test('local validation traces redact unsafe input even when PHP includes exception arguments', function () {
    $previous = ini_set('zend.exception_ignore_args', '0');
    Http::fake();
    try {
        $gateway = new FileSearchGateway;
        foreach ([
            fn () => $gateway->getStore('https://synthetic-gateway-secret@example.invalid/private'),
            fn () => $gateway->createStore("synthetic-gateway-secret\ninvalid"),
            fn () => $gateway->listStores(20, "synthetic-gateway-secret\ninvalid"),
            fn () => $gateway->getDocument('fileSearchStores/own', 'synthetic-gateway-secret'),
            fn () => $gateway->getOperation('fileSearchStores/own', 'synthetic-gateway-secret'),
        ] as $action) {
            $exception = f23bFailure($action, FileSearchFailure::Validation);
            expect((string) $exception)->not->toContain('synthetic-gateway-secret', 'example.invalid/private');
        }
        Http::assertNothingSent();
    } finally {
        ini_set('zend.exception_ignore_args', $previous);
    }
});

test('malformed remote pages redact accepted pagination tokens from messages and traces', function (bool $documents) {
    $previousArgs = ini_set('zend.exception_ignore_args', '0');
    $previousLength = ini_set('zend.exception_string_param_max_len', '1024');
    $token = 'https://example.invalid/upload?upload_id=synthetic-pagination-capability';
    $key = $documents ? 'documents' : 'fileSearchStores';
    Http::fake(['*' => Http::response([$key => 'malformed-list'])]);
    try {
        expect(ini_get('zend.exception_ignore_args'))->toBe('0');
        $gateway = new FileSearchGateway;
        $exception = f23bFailure(fn () => $documents
            ? $gateway->listDocuments('fileSearchStores/own', 20, $token)
            : $gateway->listStores(20, $token), FileSearchFailure::MalformedResponse);
        expect($exception->getMessage())->not->toContain($token)
            ->and($exception->getTraceAsString())->not->toContain($token)
            ->and(json_encode($exception->getTrace(), JSON_THROW_ON_ERROR))->not->toContain($token);
        $frames = array_values(array_filter($exception->getTrace(), fn (array $frame) => ($frame['class'] ?? null) === FileSearchGateway::class && ($frame['function'] ?? null) === 'page'));
        expect($frames)->toHaveCount(1)
            ->and($frames[0]['args'][3])->toBeInstanceOf(SensitiveParameterValue::class);
        Http::assertSent(fn (Request $request) => $request->data()['pageToken'] === $token);
        Http::assertSentCount(1);
    } finally {
        ini_set('zend.exception_ignore_args', $previousArgs);
        ini_set('zend.exception_string_param_max_len', $previousLength);
    }
})->with(['stores' => false, 'documents' => true]);

test('observed upload fixture preserves provisional identities and exact official GET route without completion', function (bool $finalize) {
    $payload = json_decode(file_get_contents(__DIR__.'/../Fixtures/file-search/upload-operation-done-absent.json'), true, 32, JSON_THROW_ON_ERROR);
    $store = $payload['response']['parent'];
    expect(strlen($payload['name']))->toBe(116)->and(strlen($payload['response']['documentName']))->toBe(108);
    Http::fake(fn ($request) => $request->hasHeader('X-Goog-Upload-Protocol')
        ? Http::response('', 200, ['X-Goog-Upload-URL' => f23bUrl($store)])
        : Http::response($payload, 200, ['X-Goog-Upload-Status' => 'final']));
    $gateway = new FileSearchGateway;
    $pdf = f23bPdf();
    try {
        $operation = $finalize
            ? $gateway->finishUpload($gateway->startUpload($store, fstat($pdf)['size'], 'synthetic-document'), $pdf)
            : $gateway->getOperation($store, $payload['name']);
        expect($operation->name)->toBe($payload['name'])->and($operation->documentName)->toBe($payload['response']['documentName'])
            ->and($operation->done)->toBeFalse()->and($operation->donePresent)->toBeFalse()->and($operation->errorCode)->toBeNull();
        if (! $finalize) {
            Http::assertSent(fn (Request $request) => $request->method() === 'GET'
                && $request->url() === 'https://generativelanguage.googleapis.com/v1beta/'.$payload['name']);
        } else {
            rewind($pdf);
            f23bFailure(fn () => $gateway->finishUpload(new UploadSession(f23bUrl($store), $store, fstat($pdf)['size'], new stdClass), $pdf), FileSearchFailure::Validation);
        }
        Http::assertSentCount($finalize ? 2 : 1);
    } finally {
        fclose($pdf);
    }
})->with([false, true]);

test('observed upload exception rejects explicit done contradictions malformed results and foreign identities', function (array $changes) {
    $payload = ['name' => 'fileSearchStores/own/upload/operations/op',
        'response' => ['parent' => 'fileSearchStores/own', 'documentName' => 'fileSearchStores/own/documents/doc']];
    Http::fake(['*' => Http::response(array_replace($payload, $changes))]);
    f23bFailure(fn () => (new FileSearchGateway)->getOperation('fileSearchStores/own', $payload['name']), FileSearchFailure::MalformedResponse);
})->with([
    'explicit null' => [['done' => null]], 'explicit false' => [['done' => false]],
    'string' => [['done' => 'true']], 'integer' => [['done' => 1]],
    'null error is present' => [['error' => null]], 'both results' => [['error' => ['code' => 8]]],
    'foreign operation' => [['name' => 'fileSearchStores/other/upload/operations/op']],
    'changed operation' => [['name' => 'fileSearchStores/own/upload/operations/other']],
    'ordinary route' => [['name' => 'fileSearchStores/own/operations/op']],
    'foreign parent' => [['response' => ['parent' => 'fileSearchStores/other', 'documentName' => 'fileSearchStores/own/documents/doc']]],
    'foreign document' => [['response' => ['parent' => 'fileSearchStores/own', 'documentName' => 'fileSearchStores/other/documents/doc']]],
    'parent required' => [['response' => ['documentName' => 'fileSearchStores/own/documents/doc']]],
    'null parent' => [['response' => ['parent' => null, 'documentName' => 'fileSearchStores/own/documents/doc']]],
    'bare document' => [['response' => ['parent' => 'fileSearchStores/own', 'documentName' => 'doc']]],
    'null response' => [['response' => null]], 'array response' => [['response' => []]],
    'scalar response' => [['response' => 'bad']], 'empty response' => [['response' => (object) []]],
]);
