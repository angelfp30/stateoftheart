<?php

use App\Models\AnalysisRun;
use App\Models\RunFileSearch;
use App\Models\RunScientificProcessing;
use App\Models\RunStage;
use App\Services\FileSearch\FileSearchAdmission;
use App\Services\FileSearch\FileSearchCoordinationException;
use App\Services\FileSearch\FileSearchDocumentClock;
use App\Services\FileSearch\FileSearchTrial;
use App\Services\FileSearch\FileSearchTrialAuthorization;
use App\Services\FileSearch\FileSearchTrialWorker;
use App\Services\Operations\SystemdWorkerBoundary;
use App\Support\TestingDatabaseGuard;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\WorkerStarting;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;
use Tests\Support\FileSearchQueueSimulationClock;
use Tests\Support\FileSearchTrialFakeProvider;
use Tests\Support\LinuxElapsedClock;
use Tests\Support\LinuxWorkerDiagnostics;
use Tests\Support\ScientificFixtures;

// Test fixture, never a production runner. Laravel owns reservation, alarm and execution.
require dirname(__DIR__, 2).'/vendor/autoload.php';
[$script, $descriptorPath, $mode, $marker] = $argv;
$bootRecorded = false;
$startupPhase = 'bootstrap';
$startupReported = false;
// Reserve only diagnostic memory, not additional job time. Covers fatal PHP startup errors.
$diagnosticReserve = str_repeat('x', 131072);
register_shutdown_function(static function () use (&$bootRecorded, &$startupReported, &$startupPhase, &$diagnosticReserve, $marker): void {
    $last = error_get_last();
    if ($bootRecorded || $startupReported || $last === null
        || ! in_array($last['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
        return;
    }
    $diagnosticReserve = null;
    LinuxWorkerDiagnostics::publish(new ErrorException($last['message'], 0, $last['type'], $last['file'], $last['line']),
        $marker, ['phase' => $startupPhase], startup: true);
});
$emit = static function (string $event, array $data = []) use ($marker): void {
    $bytes = json_encode(['event' => $event, 'monotonic' => hrtime(true) / 1e9,
        'wall' => microtime(true), 'pid' => getmypid(), ...$data], JSON_THROW_ON_ERROR)."\n";
    if (file_put_contents($marker, $bytes, FILE_APPEND | LOCK_EX) !== strlen($bytes)) {
        throw new RuntimeException('Operational marker unavailable.');
    }
};
try {
    if (PHP_OS_FAMILY !== 'Linux' || getenv('APP_ENV') !== 'testing') {
        throw new RuntimeException('Linux testing only.');
    }
    $app = require dirname(__DIR__, 2).'/bootstrap/app.php';
    $app->loadEnvironmentFrom('.env.testing');
    $app->make(Kernel::class)->bootstrap();
    TestingDatabaseGuard::assertSafe($app);
    if (! extension_loaded('pcntl') || ! extension_loaded('posix')
    ) {
        throw new RuntimeException('A systemd-supervised Linux process with PCNTL/POSIX is required.');
    }

    $startupPhase = 'descriptor';
    $fixture = json_decode(file_get_contents($descriptorPath), true, 32, JSON_THROW_ON_ERROR);
    $targetKind = $fixture['target_kind'] ?? 'create_store';
    // Diagnostic allowlist only; never publish Environment or full unit output.
    $codePaths = static function (): array {
        $paths = [base_path(), ...array_map(static fn ($path) => base_path($path),
            ['artisan', 'app', 'bootstrap', 'config', 'vendor', 'ops'])];
        $parent = dirname(base_path());
        while (true) {
            $paths[] = $parent;
            if ($parent === dirname($parent)) {
                break;
            }
            $parent = dirname($parent);
        }

        $realBase = realpath(base_path());
        if ($realBase !== false) {
            $parent = $realBase;
            while (true) {
                $paths[] = $parent;
                if ($parent === dirname($parent)) {
                    break;
                }
                $parent = dirname($parent);
            }
        }

        return array_map(static function ($path): array {
            clearstatcache(true, $path);
            $real = realpath($path);
            // Probe effective namespace access without changing existing file contents.
            if (is_dir($path)) {
                $probe = $path.'/.sota-write-probe-'.bin2hex(random_bytes(12));
                $opened = @mkdir($probe, 0700);
                if ($opened && ! rmdir($probe)) {
                    throw new RuntimeException('Cannot remove unexpected writable code probe.');
                }
            } else {
                $handle = @fopen($path, 'r+');
                $opened = $handle !== false;
                if ($handle !== false) {
                    fclose($handle);
                }
            }

            return ['path' => $path, 'realpath' => $real, 'symlink' => is_link($path),
                'uid' => fileowner($path), 'gid' => filegroup($path),
                'mode' => sprintf('%04o', fileperms($path) & 07777),
                'writable' => is_writable($path), 'write_opened' => $opened];
        }, array_values(array_unique($paths)));
    };
    $snapshot = static function () use ($codePaths, $descriptorPath, $fixture, $marker): array {
        $unit = basename(trim(explode('0::', file_get_contents('/proc/self/cgroup'))[1]));
        $fields = ['InactiveExitTimestampMonotonic', 'User', 'Group', 'MainPID', 'InvocationID', 'ControlGroup', 'CapabilityBoundingSet',
            'AmbientCapabilities', 'NoNewPrivileges', 'NotifyAccess', 'KillMode', 'UMask',
            'ProtectSystem', 'ReadWritePaths', 'ReadOnlyPaths', 'SupplementaryGroups'];
        $all = new Process(['/usr/bin/systemctl', 'show', $unit, '--all', '--no-pager',
            '--property='.implode(',', $fields)]);
        $all->setTimeout(3);
        $all->mustRun();
        $default = new Process(['/usr/bin/systemctl', 'show', $unit, '--no-pager']);
        $default->setTimeout(3);
        $default->mustRun();
        $properties = SystemdWorkerBoundary::parseProperties($default->getOutput());

        $runtimeLocks = [];
        foreach (['document-locks', 'file-search-locks'] as $name) {
            $path = storage_path('framework/testing/'.$name);
            clearstatcache(true, $path);
            if (! is_dir($path) || is_link($path)) {
                throw new RuntimeException('CI shared lock root unavailable: '.$name);
            }
            $files = [];
            foreach (glob($path.'/*.lock') as $file) {
                $files[] = ['gid' => filegroup($file), 'mode' => sprintf('%04o', fileperms($file) & 07777),
                    'writable' => is_writable($file), 'symlink' => is_link($file)];
            }
            $runtimeLocks[$name] = ['uid' => fileowner($path), 'gid' => filegroup($path),
                'mode' => sprintf('%04o', fileperms($path) & 07777), 'writable' => is_writable($path),
                'files' => $files];
        }

        $inputs = [];
        foreach (['descriptor' => $descriptorPath, 'envelope' => $fixture['prefix'].'.json',
            'journal' => $fixture['prefix'].'.jsonl', 'marker' => $marker,
            'signed_directory' => dirname($descriptorPath), 'signed_ancestor' => dirname($descriptorPath, 2),
            'documents' => $fixture['documents_root'], 'local' => $fixture['local_root']] as $name => $path) {
            clearstatcache(true, $path);
            $inputs[$name] = ['path' => $path, 'realpath' => realpath($path), 'symlink' => is_link($path),
                'uid' => fileowner($path), 'gid' => filegroup($path),
                'mode' => sprintf('%04o', fileperms($path) & 07777),
                'readable' => is_readable($path), 'writable' => is_writable($path)];
        }

        return ['fixture_inputs' => $inputs, 'runtime_locks' => $runtimeLocks, 'groups' => posix_getgroups(), 'code_paths' => $codePaths(),
            'authority_writable' => is_writable($descriptorPath),
            'envelope_writable' => is_writable($fixture['prefix'].'.json'),
            'journal_writable' => is_writable($fixture['prefix'].'.jsonl'),
            'authority_directory_writable' => is_writable(dirname($descriptorPath)),
            'name' => $unit, 'uid' => posix_geteuid(), 'gid' => posix_getegid(), 'umask' => sprintf('%04o', umask()), 'all' => SystemdWorkerBoundary::parseProperties($all->getOutput()),
            'default_capability_present' => array_key_exists('CapabilityBoundingSet', $properties),
            'default_capability_value' => $properties['CapabilityBoundingSet'] ?? null,
            'process_security' => SystemdWorkerBoundary::processSecurity(file_get_contents('/proc/self/status'))];
    };
    $pause = static function () use ($emit): never {
        $emit('paused');
        while (true) {
            usleep(10000);
        }
    };
    $startupPhase = 'configuration';
    config([
        'file_search.allow_real' => false, 'file_search.api_key' => 'synthetic-linux-key',
        'file_search.provider_project_key' => 'projects/123456789012',
        'file_search.operational_policy' => $fixture['policy'] ?? FileSearchTrial::policy(),
        'filesystems.disks.documents.root' => $fixture['documents_root'],
        'filesystems.disks.local.root' => $fixture['local_root'],
        'cache.default' => 'array',
    ]);
    Storage::forgetDisk('documents');
    Storage::forgetDisk('local');
    $startupPhase = 'scientific-clock';
    if (isset($fixture['science'])) {
        app()->instance(FileSearchDocumentClock::class, new LinuxElapsedClock(
            CarbonImmutable::parse($fixture['clock']), $fixture['clock_monotonic']));
    } elseif (isset($fixture['clock'])) {
        app()->instance(FileSearchDocumentClock::class, new FileSearchQueueSimulationClock(CarbonImmutable::parse($fixture['clock'])));
    }
    $startupPhase = 'fake-provider';
    $provider = new FileSearchTrialFakeProvider($fixture['run_id']);
    $startupPhase = 'http-fake';
    Http::preventStrayRequests();
    Http::fake(['https://generativelanguage.googleapis.com/*' => function ($request) use ($mode, $emit, $pause, $provider) {
        if (DB::transactionLevel() !== 0) {
            throw new RuntimeException('Transaction spans fake HTTP.');
        }
        $emit('http', ['method' => $request->method()]);
        if ($mode === 'http-timeout-descendants') {
            // A real child and grandchild escape the session but remain inside the cgroup.
            // No helper sends a timeout signal to the worker.
            $descendant = new Process([PHP_BINARY, __DIR__.'/file_search_linux_descendant.php', 'escape']);
            $descendant->setTimeout(null);
            $descendant->start();
            $emit('descendant', ['child_pid' => $descendant->getPid()]);
            $pause();
        }
        if ($mode === 'http-timeout' || $mode === 'failure-db-lock' || $mode === 'reservation-latency') {
            $pause();
        }
        if (str_starts_with($mode, 'query-db-lock')) {
            $emit('query_wait');
            DB::select('select pg_advisory_lock(77382041)');
            throw new RuntimeException('The injected database lock was unexpectedly released.');
        }

        return $provider($request);
    }]);
    $startupPhase = 'authorization';
    $authorization = FileSearchTrialAuthorization::forTesting($fixture['prefix'].'.json',
        $fixture['public'], $fixture['hash'], $fixture['prefix'].'.jsonl');
    $startupPhase = 'boot-query';
    $selfStat = file_get_contents('/proc/self/stat');
    $selfFields = explode(' ', substr($selfStat, strrpos($selfStat, ')') + 2));
    $emit('boot', ['start_ticks' => $selfFields[19], 'invocation_id' => getenv('INVOCATION_ID'), 'group' => posix_getpgrp(), 'session' => posix_getsid(0),
        'pcntl' => extension_loaded('pcntl'), 'posix' => extension_loaded('posix'),
        'backend_pid' => DB::selectOne('select pg_backend_pid() as id')->id]);
    $bootRecorded = true;
    $diagnosticReserve = null;

    require_once __DIR__.'/file_search_linux_fixtures.php';
    linuxObserveCrashBoundary($targetKind, $mode, static function () use ($mode, $emit, $pause): void {
        $emit('boundary', ['boundary' => $mode]);
        $pause();
    });
    Event::listen(WorkerStarting::class, static function (WorkerStarting $event) use ($emit, $snapshot): void {
        $emit('options', ['connection' => $event->connectionName, 'queue' => $event->queue,
            'timeout' => $event->workerOptions->timeout, 'tries' => $event->workerOptions->maxTries,
            'name' => $event->workerOptions->name, 'unit' => $snapshot()]);
    });
    Event::listen(JobProcessing::class, static function (JobProcessing $event) use ($emit, $mode): void {
        $emit('processing', ['job_id' => (int) $event->job->getJobId(),
            'timeout' => $event->job->timeout(), 'attempts' => $event->job->attempts(),
            'async_signals' => pcntl_async_signals(),
            'backend_pid' => DB::selectOne('select pg_backend_pid() as id')->id,
            'connection' => $event->connectionName, 'queue' => $event->job->getQueue(),
            'reserved_at' => $event->job->getJobRecord()->reserved_at,
            'queue_wall' => (float) now()->format('U.u'),
            'postgres_check' => DB::selectOne('show client_connection_check_interval')->client_connection_check_interval]);
        if (str_starts_with($mode, 'diagnostic-')) {
            $directory = storage_path('framework/testing/linux-operational');
            $probe = $directory.'/.worker-probe-'.bin2hex(random_bytes(12));
            try {
                $handle = @fopen($probe, 'x');
            } catch (Throwable) {
                $handle = false;
            }
            if ($handle !== false) {
                fclose($handle);
                unlink($probe);
            }
            $acl = new Process(['getfacl', '--omit-header', '--numeric', $directory]);
            $acl->setTimeout(3);
            $acl->mustRun();
            $emit('diagnostic_target', ['uid' => fileowner($directory), 'gid' => filegroup($directory),
                'mode' => sprintf('%04o', fileperms($directory) & 07777), 'acl' => $acl->getOutput(),
                'worker_can_create' => $handle !== false, 'worker_uid' => posix_geteuid(),
                'worker_gid' => posix_getegid()]);
        }
        if ($mode === 'diagnostic-throw') {
            throw new RuntimeException('synthetic-known-job-exception');
        }
        if ($mode === 'diagnostic-return') {
            // Exercise Laravel's existing deleted-job return path without invoking transport.
            $event->job->delete();
        }
        if ($mode === 'before-processing-stall') {
            while (true) {
                usleep(10000);
            }
        }
        if ($mode === 'reservation-latency') {
            DB::select('select pg_sleep(2)');
        }
    });
    Event::listen(JobProcessed::class, static fn () => $emit('processed'));
    Event::listen(JobExceptionOccurred::class, static function (JobExceptionOccurred $event) use ($marker, $fixture): void {
        LinuxWorkerDiagnostics::publish($event->exception, $marker,
            ['run_id' => $fixture['run_id'], 'job_id' => $event->job->getJobId()]);
    });
    $result = app(FileSearchTrialWorker::class)->within($authorization, 'synthetic-operator',
        static function () use ($fixture, $mode, $emit, $pause, $snapshot): int {
            if (($fixture['action'] ?? 'work') === 'cleanup') {
                $p = RunFileSearch::findOrFail($fixture['run_id']);
                app(FileSearchAdmission::class)->cleanup($p->run->project->user, $p->run_id, true, true);

                return 0;
            }

            if ($fixture['science'] ?? false) {
                $run = AnalysisRun::findOrFail($fixture['run_id']);
                ScientificFixtures::fake($run, static function () use ($mode, $emit, $pause) {
                    $emit('http', ['science' => true]);
                    if (str_starts_with($mode, 'query-db-lock')) {
                        $emit('query_wait');
                        DB::select('select pg_advisory_lock(77382041)');
                    }
                    if ($mode === 'http-timeout-descendants') {
                        $child = new Process([PHP_BINARY, __DIR__.'/file_search_linux_descendant.php', 'escape']);
                        $child->setTimeout(null);
                        $child->start();
                        $emit('descendant', ['child_pid' => $child->getPid()]);
                    }
                    if (in_array($mode, ['http-timeout-descendants', 'science-no-receipt'], true)) {
                        $pause();
                    }

                    return null;
                }, providerContract: true);
                DB::connection()->beforeStartingTransaction(static function () use ($run, $mode, $emit, $pause): void {
                    if ($mode !== 'science-receipt') {
                        return;
                    }
                    $stage = RunStage::where('run_id', $run->id)->orderBy('position')->firstOrFail();
                    $processing = RunScientificProcessing::findOrFail($run->id);
                    $receipt = 'private/scientific-receipts/'.$run->id.'/'.$processing->fingerprint.'/'.$stage->id.'.enc';
                    if (Storage::disk('local')->exists($receipt)) {
                        $emit('receipt');
                        $pause();
                    }
                });
                $arguments = app(FileSearchTrialWorker::class)->daemonArguments($fixture['run_id'], true);
                $arguments['--max-jobs'] = 1;
            } else {
                $arguments = app(FileSearchTrialWorker::class)->daemonArguments($fixture['run_id']);
            }
            if ($mode === 'initialization' || str_starts_with($mode, 'diagnostic-')) {
                $arguments['--max-jobs'] = 1;
            }
            if ($mode === 'incomplete-notify') {
                $socket = stream_socket_client('udg://'.getenv('NOTIFY_SOCKET'));
                fwrite($socket, 'READY=');
                $emit('incomplete_notify', ['unit' => $snapshot()]);
                fclose($socket);
                $pause();
            }
            if ($mode === 'missing-notify') {
                putenv('NOTIFY_SOCKET');
            }

            if ($mode === 'mutable-code') {
                // Data-only writable root: no executable is loaded from it.
                // Exercise the actual production guard, not a test replacement.
                linuxUseMutableCodeRoot(app(), $fixture['mutable_code_root']);
            }

            return Artisan::call('queue:work', $arguments);
        });
    $emit('exit', ['code' => $result]);
    exit($result);
} catch (Throwable $exception) {
    if (! $bootRecorded) {
        $startupReported = true;
        LinuxWorkerDiagnostics::publish($exception, $marker, ['phase' => $startupPhase], startup: true);
        exit(1);
    }
    $emit('fixture_error', ['exception' => LinuxWorkerDiagnostics::exception($exception),
        'code_paths' => $codePaths(), 'uid' => posix_geteuid(),
        'gid' => posix_getegid(), 'groups' => posix_getgroups(), 'type' => $exception instanceof FileSearchCoordinationException ? $exception->reason
        : (str_starts_with($exception->getMessage(), 'worker_boundary_') ? $exception->getMessage() : get_class($exception))]);
    exit(1);
}
