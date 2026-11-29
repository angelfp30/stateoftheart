<?php

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\Support\LinuxFileSearchProcess as Observer;
use Tests\TestCase;

require_once __DIR__.'/../Support/file_search_linux_fixtures.php';
require_once __DIR__.'/../Support/private_runtime_disks.php';

if (PHP_OS_FAMILY !== 'Linux') {
    test('systemd lifecycle evidence requires Linux')->skip('Windows cannot certify systemd.');

    return;
}

pest()->extend(TestCase::class)->use(DatabaseMigrations::class);
beforeEach(fn () => linuxConfigureFixture());

test('missing or incomplete startup notification cannot reserve or execute a job', function (string $mode) {
    [, , $prefix, $descriptor] = linuxTrial();
    $worker = new Observer($descriptor, $mode, $prefix.'.startup.events');
    try {
        $boot = $worker->awaitEvent('boot');
        expect(Observer::waitUntil(fn () => ! $worker->rootRunning() && $worker->liveMembers() === [], 25))->toBeTrue();
        if ($mode === 'missing-notify') {
            expect($worker->awaitEvent('fixture_error')['type'])->toBe('worker_boundary_notify_socket');
            expect($worker->event('options'))->not->toBeNull();
        } else {
            expect($worker->event('incomplete_notify'))->not->toBeNull();
            expect($worker->event('fixture_error'))->toBeNull()->and($worker->event('options'))->toBeNull();
            expect($worker->properties()['Result'])->toBe('timeout');
            $unitStart = (int) $worker->event('incomplete_notify')['unit']['all']['InactiveExitTimestampMonotonic'] / 1e6;
            expect($unitStart)->toBeGreaterThan(0);
            expect(hrtime(true) / 1e9 - $unitStart)->toBeGreaterThanOrEqual(19)->toBeLessThanOrEqual(25);
        }
        expect($worker->event('processing'))->toBeNull()->and($worker->event('http'))->toBeNull();
        expect(DB::table('jobs')->whereNotNull('reserved_at')->count())->toBe(0);
        expect(Observer::waitUntil(fn () => DB::selectOne('select count(*) as n from pg_stat_activity where pid = ?', [$boot['backend_pid']])->n === 0, 5))->toBeTrue();
    } finally {
        $worker->killAndConfirm();
    }
})->with(['missing-notify', 'incomplete-notify']);

test('a reservation whose processing notification never completes remains externally bounded', function () {
    [, , $prefix, $descriptor] = linuxTrial();
    $worker = new Observer($descriptor, 'before-processing-stall', $prefix.'.reservation.events');
    try {
        $start = $worker->awaitEvent('processing');
        expect(Observer::waitUntil(fn () => ! $worker->rootRunning() && $worker->liveMembers() === [],
            max(0, $start['monotonic'] + 95 - hrtime(true) / 1e9)))->toBeTrue();
        expect(hrtime(true) / 1e9 - $start['monotonic'])->toBeLessThanOrEqual(95);
        expect($worker->event('http'))->toBeNull();
    } finally {
        $worker->killAndConfirm();
    }
});

test('PostgreSQL disconnect baseline is observed without releasing the artificial lock', function () {
    [, , $prefix, $descriptor] = linuxTrial();
    $blocker = DB::build(config('database.connections.pgsql'));
    $blocker->select('select pg_advisory_lock(77382041)');
    $worker = new Observer($descriptor, 'query-db-lock-no-poll', $prefix.'.baseline.events');
    try {
        $start = $worker->awaitEvent('processing');
        $worker->awaitEvent('query_wait');
        $worker->killAndConfirm(); // Deliberate service teardown, not timeout evidence.
        $gone = Observer::waitUntil(fn () => DB::selectOne('select count(*) as n from pg_stat_activity where pid = ?', [$start['backend_pid']])->n === 0, 5);
        file_put_contents(storage_path('framework/testing/linux-operational/observations.jsonl'),
            json_encode(['scenario' => 'postgres:disconnect-baseline', 'client_connection_check_ms' => 0,
                'root_and_cgroup_dead' => true, 'backend_gone_before_unblock' => $gone,
                'diagnostic_only' => true, 'transport' => 'http_fake', 'linux_approved' => false], JSON_THROW_ON_ERROR)."\n", FILE_APPEND | LOCK_EX);
        // Baseline outcome is evidence, not a conformance pass for interval=0.
        expect($worker->rootRunning())->toBeFalse()->and($worker->liveMembers())->toBe([]);
    } finally {
        $worker->killAndConfirm();
        $blocker->select('select pg_advisory_unlock_all()');
        $blocker->disconnect();
    }
});

test('private runtime disks share only owner and runtime group permissions', function () {
    $previous = umask(0007); // The approved worker and required PHP-FPM runtime profile.
    $root = null;
    try {
        $root = privateRuntimeRoot();
        foreach (['documents', 'local', 'scientific_products'] as $name) {
            $disk = privateRuntimeDisk($name, $root);
            $disk->put('operational-permissions/probe', 'synthetic');
            clearstatcache();
            $fileMode = fileperms($disk->path('operational-permissions/probe')) & 0777;
            $directoryMode = fileperms($disk->path('operational-permissions')) & 0777;
            expect($fileMode)->toBe(0660, $name.' file mode '.sprintf('%04o', $fileMode))
                ->and($directoryMode)->toBe(0770, $name.' directory mode '.sprintf('%04o', $directoryMode));
            expect(filegroup($disk->path('operational-permissions/probe')))->toBe(posix_getegid());
            expect(fileperms($disk->path('operational-permissions')) & 02000)->toBe(02000);
            file_put_contents(storage_path('framework/testing/linux-operational/observations.jsonl'),
                json_encode(['scenario' => 'initialization:disk', 'disk' => $name,
                    'file_mode' => sprintf('%04o', $fileMode), 'directory_rwx' => sprintf('%04o', $directoryMode),
                    'group' => filegroup($disk->path('operational-permissions/probe')), 'setgid' => true,
                    'umask' => '0007', 'fresh_adapter' => true, 'linux_approved' => false], JSON_THROW_ON_ERROR)."\n", FILE_APPEND | LOCK_EX);
            $disk->deleteDirectory('operational-permissions');
        }
    } finally {
        umask($previous);
        if ($root !== null) {
            privateRuntimeCleanup($root);
        }
    }
});
