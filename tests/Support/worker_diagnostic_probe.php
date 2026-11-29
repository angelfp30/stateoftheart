<?php

use Symfony\Component\Process\Process;
use Tests\Support\LinuxFileSearchProcess;
use Tests\Support\LinuxWorkerDiagnostics;

// Portable diagnostic-path test only: no application boot, database or HTTP.
require dirname(__DIR__, 2).'/vendor/autoload.php';
if (getenv('APP_ENV') !== 'testing') {
    exit(2);
}
if ($argv[1] === 'emit') {
    try {
        throw new RuntimeException('synthetic-known-job-exception');
    } catch (Throwable $exception) {
        LinuxWorkerDiagnostics::publish($exception, $argv[2], ['run_id' => 1, 'job_id' => 1]);
    }
    exit(0); // Deliberately mirrors daemon exit zero after a failed job.
}
$startup = $argv[1] === 'observe-startup';
$process = $startup
    ? new Process([PHP_BINARY, __DIR__.'/file_search_linux_worker.php', 'unused-descriptor', 'initialization', $argv[2]],
        env: ['APP_ENV' => 'invalid-fixture', 'GEMINI_API_KEY' => '', 'GEMINI_PROBE_ALLOW_REAL' => 'false'])
    : new Process([PHP_BINARY, __FILE__, 'emit', $argv[2]]);
$process->run();
$observer = (new ReflectionClass(LinuxFileSearchProcess::class))->newInstanceWithoutConstructor();
(new ReflectionProperty($observer, 'marker'))->setValue($observer, $argv[2]);
(new ReflectionProperty($observer, 'process'))->setValue($observer, $process);
$observer->evidencePath = $argv[3];
try {
    $observer->awaitEvent($startup ? 'boot' : 'http', failOnJobException: true);
    throw new RuntimeException('Unexpected synthetic transport success.');
} catch (RuntimeException $exception) {
    echo json_encode(['observer_error' => str_starts_with($exception->getMessage(), $startup ? 'Terminal fixture error awaiting boot' : 'Job exception awaiting http'),
        'worker_exit' => $process->getExitCode(), 'exception' => $observer->event($startup ? 'fixture_error' : 'job_exception')['exception'],
        'http' => $observer->event('http')], JSON_THROW_ON_ERROR);
}
