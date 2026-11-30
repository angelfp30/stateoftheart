<?php

use App\Services\FileSearch\FileSearchCoordinationException;
use Illuminate\Foundation\Application;
use Symfony\Component\Process\Process;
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
        $observer->evidencePath = $marker.'.evidence';
        expect(fn () => $observer->awaitEvent('http', failOnJobException: true))
            ->toThrow(RuntimeException::class, 'Job exception awaiting http');
        // Existing tests that deliberately await exceptions must retain that event.
        expect($observer->awaitEvent('job_exception', failOnJobException: true)['event'])->toBe('job_exception');
    } finally {
        unlink($marker);
        if (is_file($marker.'.evidence')) {
            unlink($marker.'.evidence');
        }
    }
});

test('diagnostic path retains the known exception across early failure and channel errors', function (string $failure) {
    $root = sys_get_temp_dir().'/sota-diagnostic-'.bin2hex(random_bytes(12));
    mkdir($root, 0700);
    $marker = $failure === 'marker' ? $root : $root.'/events';
    $destination = $failure === 'secondary' ? $root : $root.'/observations';
    try {
        $process = new Process([PHP_BINARY,
            __DIR__.'/../Support/worker_diagnostic_probe.php', 'observe', $marker, $destination],
            env: ['APP_ENV' => 'testing']);
        $process->mustRun();
        $result = json_decode($process->getOutput(), true, 32, JSON_THROW_ON_ERROR);
        expect($result['observer_error'])->toBeTrue()->and($result['worker_exit'])->toBe(0);
        expect($result['exception']['class'])->toBe(RuntimeException::class);
        expect($result['exception']['file'])->toBe('tests/Support/worker_diagnostic_probe.php');
        expect($result['exception']['line'])->toBeGreaterThan(0);
        expect($result['http'])->toBeNull();
        if ($failure === 'secondary') {
            expect($process->getErrorOutput())->toContain('SOTA_EVIDENCE_PERSIST_FAILED ')
                ->toContain('RuntimeException')->not->toContain('synthetic-known-job-exception');
        } else {
            $record = json_decode(trim(file_get_contents($destination)), true, 32, JSON_THROW_ON_ERROR);
            expect($record['exceptions'][0]['exception'])->toBe($result['exception']);
            expect($record['http_seen'])->toBeFalse()->and($record['processed_seen'])->toBeFalse();
        }
    } finally {
        foreach (['events', 'observations'] as $file) {
            if (is_file($root.'/'.$file)) {
                unlink($root.'/'.$file);
            }
        }
        rmdir($root);
    }
})->with(['none', 'marker', 'secondary']);

test('preboot guard failure survives marker or export errors in the actual worker entrypoint', function (string $failure) {
    $root = sys_get_temp_dir().'/sota-preboot-'.bin2hex(random_bytes(12));
    mkdir($root, 0700);
    $marker = $failure === 'marker' ? $root : $root.'/events';
    $destination = $failure === 'secondary' ? $root : $root.'/observations';
    try {
        $process = new Process([PHP_BINARY, __DIR__.'/../Support/worker_diagnostic_probe.php',
            'observe-startup', $marker, $destination], env: ['APP_ENV' => 'testing']);
        $process->mustRun();
        $result = json_decode($process->getOutput(), true, 32, JSON_THROW_ON_ERROR);
        expect($result['observer_error'])->toBeTrue()->and($result['worker_exit'])->toBe(1);
        expect($result['exception']['class'])->toBe(RuntimeException::class);
        expect($result['exception']['file'])->toBe('tests/Support/file_search_linux_worker.php');
        expect($result['exception']['line'])->toBeGreaterThan(0);
        expect($result['http'])->toBeNull();
        if ($failure === 'secondary') {
            expect($process->getErrorOutput())->toContain('SOTA_EVIDENCE_PERSIST_FAILED ')
                ->toContain('startup_failures')->toContain('RuntimeException');
        } else {
            $saved = json_decode(trim(file_get_contents($destination)), true, 32, JSON_THROW_ON_ERROR);
            expect($saved['startup_failures'][0]['phase'])->toBe('bootstrap');
            expect($saved['startup_failures'][0]['exception'])->toBe($result['exception']);
            expect($saved['exceptions'])->toBe([])->and($saved['exit_code'])->toBe(1);
        }
    } finally {
        foreach (['events', 'observations'] as $file) {
            if (is_file($root.'/'.$file)) {
                unlink($root.'/'.$file);
            }
        }
        rmdir($root);
    }
})->with(['none', 'marker', 'secondary']);

test('mutable code fixture retains real runtime lock roots before the production guard', function () {
    require_once __DIR__.'/../Support/file_search_linux_fixtures.php';
    $root = sys_get_temp_dir().'/sota-code-root-'.bin2hex(random_bytes(12));
    mkdir($root, 0700);
    mkdir($root.'/original', 0700);
    mkdir($root.'/mutable', 0700);
    $app = new Application($root.'/original');
    $storage = $app->storagePath();
    $locks = $app->storagePath('framework/testing/document-locks');
    try {
        linuxUseMutableCodeRoot($app, $root.'/mutable');
        expect($app->basePath())->toBe($root.'/mutable');
        expect($app->storagePath())->toBe($storage);
        expect($app->make('path.storage'))->toBe($storage);
        expect($app->storagePath('framework/testing/document-locks'))->toBe($locks);
        expect($app->basePath('artisan'))->toBe($app->joinPaths($root.'/mutable', 'artisan'));
    } finally {
        rmdir($root.'/original');
        rmdir($root.'/mutable');
        rmdir($root);
    }
});

test('postboot fixture rejection survives an early observer failure with its specific type and origin', function () {
    $marker = tempnam(sys_get_temp_dir(), 'sota-guard-');
    $exception = LinuxWorkerDiagnostics::exception(new RuntimeException('synthetic-private-details'));
    $error = ['event' => 'fixture_error', 'type' => 'worker_boundary_mutable_code',
        'exception' => $exception, 'code_paths' => [], 'uid' => 1002, 'gid' => 1001];
    try {
        file_put_contents($marker, json_encode($error, JSON_THROW_ON_ERROR)."\n");
        $observer = (new ReflectionClass(LinuxFileSearchProcess::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty($observer, 'marker'))->setValue($observer, $marker);
        $observer->evidencePath = $marker.'.evidence';
        expect(fn () => $observer->awaitEvent('options'))
            ->toThrow(RuntimeException::class, 'Terminal fixture error awaiting options');
        $saved = json_decode(trim(file_get_contents($marker.'.evidence')), true, 32, JSON_THROW_ON_ERROR);
        expect($saved['fixture_failures'])->toBe([$error]);
        expect($saved['fixture_failures'][0]['exception']['class'])->toBe(RuntimeException::class);
        expect($saved['fixture_failures'][0]['exception']['file'])->toBe('tests/Unit/LinuxWorkerDiagnosticsTest.php');
        expect(json_encode($saved))->not->toContain('synthetic-private-details');
        expect($saved['http_seen'])->toBeFalse()->and($saved['processed_seen'])->toBeFalse();
    } finally {
        unlink($marker);
        if (is_file($marker.'.evidence')) {
            unlink($marker.'.evidence');
        }
    }
});
