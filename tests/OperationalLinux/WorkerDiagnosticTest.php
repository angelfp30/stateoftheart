<?php

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Tests\Support\LinuxFileSearchProcess as Observer;
use Tests\TestCase;

require_once __DIR__.'/../Support/file_search_linux_fixtures.php';
if (PHP_OS_FAMILY !== 'Linux') {
    test('diagnostic native path requires Ubuntu systemd')->skip('Windows does not certify this path.');

    return;
}
pest()->extend(TestCase::class)->use(DatabaseMigrations::class);
beforeEach(fn () => linuxConfigureFixture());

test('diagnostic native path distinguishes a known exception from return without HTTP', function (bool $throw) {
    [, , $prefix, $descriptor] = linuxTrial();
    $worker = new Observer($descriptor, $throw ? 'diagnostic-throw' : 'diagnostic-return', $prefix.'.diagnostic.events');
    try {
        $worker->awaitEvent('processing');
        $target = $worker->awaitEvent('diagnostic_target');
        expect($target['worker_uid'])->not->toBe($target['uid']);
        if ($throw) {
            $exception = $worker->awaitEvent('job_exception')['exception'];
            expect($exception['class'])->toBe(RuntimeException::class);
            expect($exception['file'])->toBe('tests/Support/file_search_linux_worker.php');
            expect($exception['line'])->toBeGreaterThan(0);
        } else {
            $worker->awaitEvent('processed');
            expect($worker->event('job_exception'))->toBeNull();
        }
        expect($worker->awaitEvent('exit')['code'])->toBe(0);
        expect(Observer::waitUntil(fn () => ! $worker->rootRunning() && $worker->liveMembers() === [], 10))->toBeTrue();
        expect(fn () => $worker->awaitEvent('http', failOnJobException: true))->toThrow(RuntimeException::class);
        expect($worker->event('http'))->toBeNull();
        expect($worker->preserveDiagnostics())->toBeTrue();
        $rows = file(storage_path('framework/testing/linux-operational/observations.jsonl'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $saved = json_decode($rows[array_key_last($rows)], true, 32, JSON_THROW_ON_ERROR);
        expect($saved['http_seen'])->toBeFalse()->and($saved['exit_code'])->toBe(0);
        expect($saved['processed_seen'])->toBe(! $throw);
        if ($throw) {
            expect($saved['exceptions'][0]['exception'])->toBe($exception);
        }
        if ($throw) {
            // A directory is deliberately not a writable JSONL file, on any permissions.
            expect($worker->preserveDiagnostics(dirname($descriptor)))->toBeFalse();
            expect($worker->event('job_exception')['exception'])->toBe($exception);
        }
    } finally {
        $worker->killAndConfirm(); // Also exports evidence if any earlier assertion fails.
    }
})->with([true, false]);
