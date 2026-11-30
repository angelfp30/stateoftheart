<?php

use App\Services\FileSearch\FileSearchException;
use App\Services\FileSearch\FileSearchGateway;
use App\Services\FileSearch\GatewayDiagnostic;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Support\PdfFixtureFactory;
use Tests\TestCase;

pest()->extend(TestCase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    config(['file_search.allow_real' => true, 'file_search.api_key' => 'fictitious-diagnostic-key',
        'file_search.provider_project_key' => 'projects/123456789012']);
    $this->records = [];
    Log::shouldReceive('warning')->andReturnUsing(function ($label, $data) {
        $this->records[] = $data;
    });
});

test('gateway diagnostic separates final-header JSON operation-name and type rejection without logging values', function (string $case) {
    $secret = 'NEVER-LOG-THIS';
    $url = 'https://generativelanguage.googleapis.com/upload/v1beta/fileSearchStores/own:uploadToFileSearchStore?upload_id='.$secret;
    $payload = match ($case) {
        'json' => '{'.$secret,
        'utf8' => '{"name":"'.chr(255).'"}',
        'name' => ['name' => $secret],
        'types' => ['name' => 'fileSearchStores/own/upload/operations/id', 'done' => 'true', 'response' => ['documentName' => $secret]],
        default => ['name' => 'fileSearchStores/own/upload/operations/id'],
    };
    Http::fake(fn ($request) => $request->hasHeader('X-Goog-Upload-Protocol')
        ? Http::response('', 200, ['X-Goog-Upload-URL' => $url])
        : Http::response($payload, 200, $case === 'header' ? ['X-Goog-Upload-Status' => $secret] : ['X-Goog-Upload-Status' => 'final']));
    $stream = fopen('php://temp', 'w+b');
    $bytes = PdfFixtureFactory::make('text');
    fwrite($stream, $bytes);
    rewind($stream);
    try {
        $gateway = new FileSearchGateway;
        $session = $gateway->startUpload('fileSearchStores/own', strlen($bytes), 'probe');
        try {
            $gateway->finishUpload($session, $stream);
            test()->fail('Expected failure');
        } catch (FileSearchException $error) {
            expect($error->httpStatus)->toBe(200)->and($error->outcomeUncertain)->toBeTrue()->and($error->getPrevious())->toBeNull();
        }
        $expected = ['header' => 'upload_status', 'json' => 'json_invalid', 'utf8' => 'json_encoding', 'name' => 'operation_name', 'types' => 'operation_shape'][$case];
        expect(array_column($this->records, 'category'))->toContain($expected)
            ->and(json_encode($this->records))->not->toContain($secret)->not->toContain('fictitious-diagnostic-key')->not->toContain('%PDF-');
        Http::assertSentCount(2);
    } finally {
        fclose($stream);
    }
})->with(['header', 'json', 'utf8', 'name', 'types']);

test('gateway distinguishes HTTP encoding and response limit failures', function (string $kind) {
    Http::fake(['*' => match ($kind) {
        'http' => Http::response(['error' => ['message' => 'NEVER-LOG-THIS']], 503),
        'encoding' => Http::response('{}', 200, ['Content-Encoding' => 'unsafe-secret-value']),
        'limit' => Http::response(str_repeat('x', 2097153), 200),
    }]);
    expect(fn () => (new FileSearchGateway)->getStore('fileSearchStores/own'))->toThrow(FileSearchException::class);
    expect(array_column($this->records, 'category'))->toContain(['http' => 'http', 'encoding' => 'response_encoding', 'limit' => 'response_limit'][$kind]);
    expect(json_encode($this->records))->not->toContain('NEVER-LOG-THIS')->not->toContain('unsafe-secret-value');
})->with(['http', 'encoding', 'limit']);

test('gateway transport diagnostics retain only safe class and curl errno', function () {
    $exception = new ConnectException('cURL error 28: NEVER-LOG-THIS https://secret.invalid/token', new Request('POST', 'https://secret.invalid/token'));
    GatewayDiagnostic::record(1, 'send', 'transport', $exception);
    expect($this->records[0]['curl_errno'])->toBe(28)->and($this->records[0]['exception_class'])->toBe(get_class($exception))
        ->and(json_encode($this->records))->not->toContain('NEVER-LOG-THIS')->not->toContain('secret.invalid');
});
