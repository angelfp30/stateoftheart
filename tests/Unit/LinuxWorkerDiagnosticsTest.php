<?php

use App\Services\FileSearch\FileSearchCoordinationException;
use Tests\Support\LinuxFileSearchProcess;
use Tests\Support\LinuxWorkerDiagnostics;

test('worker diagnostics omit arbitrary messages, payloads, secrets and trace arguments', function () {
    $secret = 'synthetic-sensitive-payload';
    $make = function (string $payload): Throwable {
        return new RuntimeException($payload, previous: new RuntimeException($payload));
    };
    $diagnostic = LinuxWorkerDiagnostics::exception($make($secret));
    expect($diagnostic['message'])->toBe('[redacted]');
    expect($diagnostic['class'])->toBe(RuntimeException::class);
    expect($diagnostic['file'])->toBe('tests/Unit/LinuxWorkerDiagnosticsTest.php');
    expect($diagnostic['line'])->toBeGreaterThan(0);
    expect($diagnostic['chain'])->toHaveCount(2);
    expect(json_encode($diagnostic))->not->toContain($secret)->not->toContain('args');
});

test('worker diagnostics publish only known coordination reasons', function () {
    expect(LinuxWorkerDiagnostics::exception(new FileSearchCoordinationException('store_preparation_blocked'))['message'])
        ->toBe('store_preparation_blocked');
    expect(LinuxWorkerDiagnostics::exception(new FileSearchCoordinationException('synthetic-private-reason'))['message'])
        ->toBe('[redacted]');
});

test('worker diagnostics classify filesystem errors without publishing paths or tokens', function (string $failure) {
    $exception = new RuntimeException('/private/synthetic-secret.pdf: '.$failure.' token=synthetic-secret');
    $result = LinuxWorkerDiagnostics::exception($exception);
    expect($result['message'])->toStartWith('[redacted: ');
    expect(json_encode($result))->not->toContain('synthetic-secret')->not->toContain('/private/');
})->with(['Permission denied', 'Read-only file system', 'No such file or directory']);

test('initialization observer reports a job exception before waiting for unreachable HTTP', function () {
    $marker = tempnam(sys_get_temp_dir(), 'sota-events-');
    try {
        file_put_contents($marker, json_encode(['event' => 'job_exception', 'exception' => ['message' => '[redacted]']])."\n");
        $observer = (new ReflectionClass(LinuxFileSearchProcess::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty($observer, 'marker'))->setValue($observer, $marker);
        expect(fn () => $observer->awaitEvent('http', failOnJobException: true))
            ->toThrow(RuntimeException::class, 'Job exception awaiting http');
        // Existing tests that deliberately await exceptions must retain that event.
        expect($observer->awaitEvent('job_exception', failOnJobException: true)['event'])->toBe('job_exception');
    } finally {
        unlink($marker);
    }
});
