<?php

use App\Models\FileSearchOperation;
use App\Models\RunFileSearch;
use App\Services\FileSearch\FileSearchAdmission;
use App\Services\FileSearch\FileSearchCoordinationException;
use App\Services\FileSearch\FileSearchDocumentClock;
use App\Services\FileSearch\FileSearchTrial;
use App\Services\FileSearch\FileSearchTrialAuthorization;
use App\Services\FileSearch\FileSearchTrialWorker;
use App\Support\TestingDatabaseGuard;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;
use Tests\Support\FileSearchQueueSimulationClock;
use Tests\Support\FileSearchTrialFakeProvider;

// Test fixture, never a production runner. Laravel owns reservation, alarm and execution.
require dirname(__DIR__, 2).'/vendor/autoload.php';
if (PHP_OS_FAMILY !== 'Linux' || getenv('APP_ENV') !== 'testing') {
    throw new RuntimeException('Linux testing only.');
}
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->loadEnvironmentFrom('.env.testing');
$app->make(Kernel::class)->bootstrap();
TestingDatabaseGuard::assertSafe($app);
if (! extension_loaded('pcntl') || ! extension_loaded('posix')
    || posix_getpgrp() !== getmypid() || posix_getsid(0) !== getmypid()) {
    throw new RuntimeException('An isolated Linux test session with PCNTL/POSIX is required.');
}

[$script, $descriptorPath, $mode, $marker] = $argv;
$fixture = json_decode(file_get_contents($descriptorPath), true, 32, JSON_THROW_ON_ERROR);
$targetKind = $fixture['target_kind'] ?? 'create_store';
$activeTarget = false;
$emit = static function (string $event, array $data = []) use ($marker): void {
    $bytes = json_encode(['event' => $event, 'monotonic' => hrtime(true) / 1e9,
        'wall' => microtime(true), 'pid' => getmypid(), ...$data], JSON_THROW_ON_ERROR)."\n";
    if (file_put_contents($marker, $bytes, FILE_APPEND | LOCK_EX) !== strlen($bytes)) {
        throw new RuntimeException('Operational marker unavailable.');
    }
};
$pause = static function () use ($emit): never {
    $emit('paused');
    while (true) {
        usleep(10000);
    }
};
config([
    'file_search.allow_real' => false, 'file_search.api_key' => 'synthetic-linux-key',
    'file_search.provider_project_key' => 'projects/123456789012',
    'file_search.operational_policy' => FileSearchTrial::policy(),
    'filesystems.disks.documents.root' => $fixture['documents_root'],
    'filesystems.disks.local.root' => $fixture['local_root'],
    'cache.default' => 'array',
]);
Storage::forgetDisk('documents');
Storage::forgetDisk('local');
if (isset($fixture['clock'])) {
    app()->instance(FileSearchDocumentClock::class, new FileSearchQueueSimulationClock(CarbonImmutable::parse($fixture['clock'])));
}
$provider = new FileSearchTrialFakeProvider($fixture['run_id']);
Http::preventStrayRequests();
Http::fake(['https://generativelanguage.googleapis.com/*' => function ($request) use ($mode, $emit, $pause, $provider) {
    if (DB::transactionLevel() !== 0) {
        throw new RuntimeException('Transaction spans fake HTTP.');
    }
    $emit('http', ['method' => $request->method()]);
    if ($mode === 'http-timeout-descendants') {
        // A deliberately surviving child and grandchild in the worker's group.
        // No helper sends a timeout signal to the worker.
        $descendant = new Process([PHP_BINARY, __DIR__.'/file_search_linux_descendant.php']);
        $descendant->setTimeout(null);
        $descendant->start();
        $emit('descendant', ['child_pid' => $descendant->getPid()]);
        $pause();
    }
    if ($mode === 'http-timeout' || $mode === 'failure-db-lock' || $mode === 'reservation-latency') {
        $pause();
    }
    if ($mode === 'query-db-lock') {
        $emit('query_wait');
        DB::select('select pg_advisory_lock(77382041)');
        throw new RuntimeException('The injected database lock was unexpectedly released.');
    }

    return $provider($request);
}]);
$authorization = FileSearchTrialAuthorization::forTesting($fixture['prefix'].'.json',
    $fixture['public'], $fixture['hash'], $fixture['prefix'].'.jsonl');
$emit('boot', ['group' => posix_getpgrp(), 'session' => posix_getsid(0),
    'pcntl' => extension_loaded('pcntl'), 'posix' => extension_loaded('posix'),
    'backend_pid' => DB::selectOne('select pg_backend_pid() as id')->id]);

// Crash points are Eloquent/DB/HTTP hooks in this test process only.
foreach (['prepared', 'dispatched', 'confirmed', 'awaiting_remote'] as $state) {
    Event::listen('eloquent.created: '.FileSearchOperation::class,
        static function (FileSearchOperation $operation) use ($state, $mode, $emit, $pause, $targetKind, &$activeTarget): void {
            if ($operation->kind->value !== $targetKind) {
                return;
            }
            $activeTarget = true;
            $phase = $state === 'awaiting_remote' ? 'confirmed' : $state;
            if ($operation->state->value !== $state) {
                return;
            }
            if ($mode === 'before-'.$phase.'-commit') {
                $emit('boundary', ['boundary' => $mode]);
                $pause();
            }
            if ($mode === 'after-'.$phase.'-commit') {
                DB::afterCommit(static function () use ($mode, $emit, $pause, &$activeTarget): void {
                    $emit('boundary', ['boundary' => $mode]);
                    $pause();
                });
            }
        });
}
$observeJournal = static function () use ($mode, $emit, $pause, &$activeTarget): void {
    if ($activeTarget && $mode === 'before-journal') {
        $calls = array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), 'function');
        if (in_array('beforeTransport', $calls, true) && in_array('state', $calls, true)
            && ! in_array('inspect', $calls, true)) {
            $emit('boundary', ['boundary' => $mode]);
            $pause();
        }
    }
};
DB::listen(static function (QueryExecuted $query) use ($observeJournal): void {
    if ($query->sql === 'select clock_timestamp() as instant') {
        $observeJournal();
    }
});
$clock = app(FileSearchDocumentClock::class);
if ($clock instanceof FileSearchQueueSimulationClock) {
    $clock->beforeRead = $observeJournal;
}

Event::listen(RequestSending::class, static function () use ($mode, $emit, $pause, &$activeTarget): void {
    if ($activeTarget && $mode === 'after-journal') {
        $emit('boundary', ['boundary' => $mode]);
        $pause();
    }
});
Event::listen(ResponseReceived::class, static function () use ($mode, $emit, $pause, &$activeTarget): void {
    if ($activeTarget && $mode === 'response-received') {
        $emit('boundary', ['boundary' => $mode]);
        $pause();
    }
});
Event::listen(JobProcessing::class, static function (JobProcessing $event) use ($emit, $mode): void {
    $emit('processing', ['job_id' => (int) $event->job->getJobId(),
        'timeout' => $event->job->timeout(), 'attempts' => $event->job->attempts(),
        'async_signals' => pcntl_async_signals(),
        'backend_pid' => DB::selectOne('select pg_backend_pid() as id')->id]);
    if ($mode === 'reservation-latency') {
        DB::select('select pg_sleep(2)');
    }
});
Event::listen(JobProcessed::class, static fn () => $emit('processed'));
Event::listen(JobExceptionOccurred::class, static fn () => $emit('job_exception'));
try {
    $result = app(FileSearchTrialWorker::class)->within($authorization, 'synthetic-operator',
        static function () use ($fixture): int {
            if (($fixture['action'] ?? 'work') === 'cleanup') {
                $p = RunFileSearch::findOrFail($fixture['run_id']);
                app(FileSearchAdmission::class)->cleanup($p->run->project->user, $p->run_id, true, true);

                return 0;
            }

            return Artisan::call('queue:work', app(FileSearchTrialWorker::class)->daemonArguments($fixture['run_id']));
        });
    $emit('exit', ['code' => $result]);
    exit($result);
} catch (Throwable $exception) {
    $emit('fixture_error', ['type' => $exception instanceof FileSearchCoordinationException ? $exception->reason : get_class($exception)]);
    exit(1);
}
