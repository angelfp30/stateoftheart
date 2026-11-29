<?php

use App\Services\Operations\SystemdWorkerBoundary;
use App\Services\Operations\WorkerDeadline;

test('external boundary protocol never permits idle or duplicate renewals during execution', function () {
    $p = new WorkerDeadline;
    $p->start();
    $p->popping();
    $p->popped('123');
    $p->processing('123');
    expect(fn () => $p->popping())->toThrow(RuntimeException::class, 'worker_boundary_protocol');
    expect(fn () => $p->processing('123'))->toThrow(RuntimeException::class, 'worker_boundary_protocol');
    $p->finished('123');
    $p->popping();
    $p->popped(null);
    $p->popping();
    $p->popped('124');
    expect(fn () => $p->processing('123'))->toThrow(RuntimeException::class, 'worker_boundary_job_identity');
});

test('missing or incomplete reservation cannot be mistaken for empty successful polling', function () {
    $p = new WorkerDeadline;
    expect(fn () => $p->popping())->toThrow(RuntimeException::class);
    $p->start();
    $p->popping();
    expect(fn () => $p->popping())->toThrow(RuntimeException::class);
    expect(fn () => $p->processing('123'))->toThrow(RuntimeException::class);
});

test('systemd effective time values are interpreted exactly and invalid formats fail closed', function () {
    expect(SystemdWorkerBoundary::timeUsec('1min 30s'))->toBe(90000000)
        ->and(SystemdWorkerBoundary::timeUsec('2min 30s'))->toBe(150000000)
        ->and(SystemdWorkerBoundary::timeUsec('1s'))->toBe(1000000);
    foreach (['infinity', '', '0.5s', '-1s', '1s garbage'] as $invalid) {
        expect(fn () => SystemdWorkerBoundary::timeUsec($invalid))->toThrow(RuntimeException::class);
    }
});
