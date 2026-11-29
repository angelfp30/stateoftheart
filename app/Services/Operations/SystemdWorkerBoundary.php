<?php

namespace App\Services\Operations;

use Closure;
use DateTimeInterface;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Queue\Events\JobPopping;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\WorkerStarting;
use Illuminate\Queue\Jobs\DatabaseJob;
use Illuminate\Queue\Worker;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

/** A synchronous lifecycle adapter to PID 1. It never reserves/runs jobs itself. */
final class SystemdWorkerBoundary
{
    private ?string $connection = null;

    private string $queue = '';

    private string $name = '';

    private int $seconds = 0;

    private int $runId = 0;

    private bool $active = false;

    private bool $broken = false;

    private ?float $absoluteEnd = null;

    private string $socket = '';

    private string $unit = '';

    private WorkerDeadline $protocol;

    public function __construct()
    {
        Event::listen(WorkerStarting::class, fn (WorkerStarting $e) => $this->starting($e));
        Event::listen(JobPopping::class, fn (JobPopping $e) => $this->popping($e));
        Event::listen(JobProcessing::class, fn (JobProcessing $e) => $this->processing($e));
        Event::listen(JobProcessed::class, fn (JobProcessed $e) => $this->processed($e));
        Event::listen(ConnectionEstablished::class, function (ConnectionEstablished $e): void {
            if ($this->active && ! $this->broken) {
                $this->guard(fn () => $this->postgres($e->connection));
            }
        });
    }

    public function prepare(int $runId, bool $science, ?DateTimeInterface $deadline = null): string
    {
        if ($this->active || $this->connection !== null) {
            throw new RuntimeException('worker_boundary_already_bound');
        }
        $this->runId = $runId;
        $this->connection = $science ? 'scientific_trial' : 'file_search_trial';
        $this->queue = ($science ? 'scientific-trial-' : 'file-search-trial-').$runId;
        $this->name = ($science ? 'science-' : 'document-').$runId;
        $this->seconds = $science ? 150 : 90;
        $this->absoluteEnd = $deadline === null ? null : hrtime(true) / 1e9
            + ((float) $deadline->format('U.u') - (float) now()->format('U.u'));
        $this->protocol = new WorkerDeadline;
        // Laravel still performs the actual database pop, reservation and transaction.
        // A pop exception cannot be confused with a successfully empty queue.
        Worker::popUsing($this->name, function (Closure $pop, string $queue) {
            if (! $this->active || $this->broken || $queue !== $this->queue) {
                throw new RuntimeException('worker_boundary_pop_scope');
            }
            $job = $pop($queue);
            $this->guard(fn () => $this->protocol->popped($job === null ? null : (string) $job->getJobId()));

            return $job;
        });

        return $this->name;
    }

    public function reset(): void
    {
        $this->connection = null;
        $this->active = false;
        $this->broken = false;
    }

    public function assertActive(): void
    {
        if (! $this->active || $this->broken) {
            throw new RuntimeException('worker_boundary_inactive');
        }
    }

    private function starting(WorkerStarting $e): void
    {
        if ($this->connection === null || $e->connectionName !== $this->connection) {
            return;
        }
        $this->guard(function () use ($e): void {
            if ($e->queue !== $this->queue || $e->workerOptions->timeout !== $this->seconds
                || $e->workerOptions->maxTries !== 1 || $e->workerOptions->name !== $this->name) {
                throw new RuntimeException('worker_boundary_options');
            }
            $this->verifyManager();
            $this->protocol->start();
            $this->active = true;
            // Ready before any reservation SQL. Startup is independently bounded by PID 1.
            $this->notify(true);
            $this->verifyReady();
            $this->postgres(DB::connection());
        });
    }

    private function popping(JobPopping $e): void
    {
        if ($this->connection === null || $e->connectionName !== $this->connection) {
            return;
        }
        $this->guard(function () use ($e): void {
            $this->assertActive();
            if ($e->queue !== $this->queue) {
                throw new RuntimeException('worker_boundary_queue');
            }
            $this->protocol->popping();
            $this->notify();
        });
    }

    private function processing(JobProcessing $e): void
    {
        if ($this->connection === null || $e->connectionName !== $this->connection) {
            return;
        }
        $this->guard(function () use ($e): void {
            $this->assertActive();
            $job = $e->job;
            if (! $job instanceof DatabaseJob || $job->getQueue() !== $this->queue
                || $job->getConnectionName() !== $this->connection
                || $job->timeout() !== $this->seconds || $job->maxTries() !== 1) {
                throw new RuntimeException('worker_boundary_reserved_profile');
            }
            $this->protocol->processing((string) $job->getJobId());
            // Do not let slow reservation consume the lease/redelivery safety margin.
            $retry = $this->seconds === 150 ? 210 : 120;
            $reservedAt = $job->getJobRecord()->__get('reserved_at');
            if (! is_int($reservedAt) || $reservedAt <= 0
                || $reservedAt + $retry - (float) now()->format('U.u') <= $this->seconds + 5) {
                throw new RuntimeException('worker_boundary_reservation_margin');
            }
            $this->notify();
        });
    }

    private function processed(JobProcessed $e): void
    {
        if ($this->connection === null || $e->connectionName !== $this->connection) {
            return;
        }
        // No heartbeat at exceptions or failure handling: those paths can block on SQL.
        $this->guard(fn () => $this->protocol->finished((string) $e->job->getJobId()));
    }

    private function guard(Closure $operation): void
    {
        if ($this->broken) {
            throw new RuntimeException('worker_boundary_broken');
        }
        try {
            $operation();
        } catch (Throwable $e) {
            // Even if Laravel catches the exception, it can never renew this watchdog.
            $this->broken = true;
            throw $e;
        }
    }

    private function postgres(Connection $connection): void
    {
        if ($connection->getDriverName() !== 'pgsql') {
            throw new RuntimeException('worker_boundary_postgres');
        }
        $milliseconds = getenv('STATEOFTHEART_PG_CHECK_MS');
        if ($milliseconds !== '250' && ! (app()->environment('testing') && $milliseconds === '0')) {
            throw new RuntimeException('worker_boundary_pg_profile');
        }
        // Only this process's operational connection. No web/global setting is changed.
        $pdo = $connection->getPdo();
        $pdo->exec("SET client_connection_check_interval = '".$milliseconds."ms'");
        $identity = 'sota:'.($this->seconds === 150 ? 's' : 'd').':'.$this->runId.':'.getenv('INVOCATION_ID');
        $pdo->exec("SET application_name = '".$identity."'");

    }

    private function notify(bool $ready = false): void
    {
        $microseconds = $this->seconds * 1000000;
        if ($this->absoluteEnd !== null) {
            $microseconds = min($microseconds, (int) floor(($this->absoluteEnd - hrtime(true) / 1e9) * 1000000));
        }
        if ($microseconds <= 0) {
            throw new RuntimeException('worker_boundary_absolute_deadline');
        }
        // A single datagram from the MAINPID; never systemd-notify helpers/child heartbeats.
        $message = ($ready ? "READY=1\n" : '').'WATCHDOG_USEC='.$microseconds."\nWATCHDOG=1";
        $address = str_starts_with($this->socket, '@') ? "\0".substr($this->socket, 1) : $this->socket;
        $stream = @stream_socket_client('udg://'.$address, $error, $reason, 1);
        if ($stream === false) {
            throw new RuntimeException('worker_boundary_notify_unavailable');
        }
        try {
            stream_set_blocking($stream, false);
            if (@fwrite($stream, $message) !== strlen($message)) {
                throw new RuntimeException('worker_boundary_notify_incomplete');
            }
        } finally {
            fclose($stream);
        }
    }

    private function verifyManager(): void
    {
        if (PHP_OS_FAMILY !== 'Linux' || PHP_SAPI !== 'cli'
            || ! extension_loaded('pcntl') || ! extension_loaded('posix')) {
            throw new RuntimeException('worker_boundary_platform');
        }
        $group = file_get_contents('/proc/self/cgroup');
        if ($group === false || preg_match('~^0::(/[^\n]+\.service)$~m', $group, $match) !== 1) {
            throw new RuntimeException('worker_boundary_cgroup_v2');
        }
        $unit = basename($match[1]);
        $this->unit = $unit;
        $expected = 'stateoftheart-'.($this->seconds === 150 ? 'science' : 'document').'@'.$this->runId.'.service';
        if ($unit !== $expected && (! app()->environment('testing') || preg_match('/\Astateoftheart-ci-[a-f0-9]{24}\.service\z/', $unit) !== 1)) {
            throw new RuntimeException('worker_boundary_unit_identity');
        }
        $expectedProperties = ['MainPID' => (string) getmypid(), 'Type' => 'notify', 'NotifyAccess' => 'main',
            'KillMode' => 'control-group', 'SendSIGKILL' => 'yes', 'Restart' => 'no',
            'WatchdogSignal' => '9', 'KillSignal' => '9', 'FinalKillSignal' => '9',
            'Delegate' => 'no', 'NoNewPrivileges' => 'yes', 'ProtectControlGroups' => 'yes',
            'ProtectSystem' => 'strict', 'CapabilityBoundingSet' => '', 'AmbientCapabilities' => '', 'ControlGroup' => $match[1],
            'InvocationID' => (string) getenv('INVOCATION_ID')];
        $fields = [...array_keys($expectedProperties), 'WatchdogUSec', 'TimeoutStopUSec',
            'TimeoutAbortUSec', 'TimeoutStartUSec', 'RuntimeMaxUSec'];
        $show = new Process(['/usr/bin/systemctl', 'show', $unit, '--all', '--no-pager',
            '--property='.implode(',', $fields)]);
        $show->setTimeout(3);
        $show->mustRun();
        $properties = self::parseProperties($show->getOutput());
        self::assertProperties($properties, $expectedProperties);
        $status = file_get_contents('/proc/self/status');
        self::processSecurity($status === false ? '' : $status);
        if (preg_match('/\A[a-f0-9]{32}\z/', (string) getenv('INVOCATION_ID')) !== 1
            || self::timeUsec($properties['WatchdogUSec'] ?? '') !== $this->seconds * 1000000
            || self::timeUsec($properties['TimeoutStopUSec'] ?? '') > 1000000
            || self::timeUsec($properties['TimeoutAbortUSec'] ?? '') > 1000000
            || self::timeUsec($properties['TimeoutStartUSec'] ?? '') > 20000000
            || self::timeUsec($properties['RuntimeMaxUSec'] ?? '') > ($this->seconds === 150 ? 3600 : 10800) * 1000000
            || (int) getenv('WATCHDOG_USEC') !== $this->seconds * 1000000) {
            throw new RuntimeException('worker_boundary_unit_deadlines');
        }
        if (posix_geteuid() === 0) {
            throw new RuntimeException('worker_boundary_privileged_worker');
        }
        foreach (['artisan', 'app', 'bootstrap', 'config', 'vendor', 'ops'] as $path) {
            if (is_writable(base_path($path))) {
                throw new RuntimeException('worker_boundary_mutable_code');
            }
        }
        $this->socket = (string) getenv('NOTIFY_SOCKET');
        if ($this->socket === '' || ! in_array($this->socket[0], ['/', '@'], true)) {
            throw new RuntimeException('worker_boundary_notify_socket');
        }
    }

    private function verifyReady(): void
    {
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $state = new Process(['/usr/bin/systemctl', 'show', $this->unit, '--property=ActiveState', '--value']);
            $state->setTimeout(1);
            $state->mustRun();
            if (trim($state->getOutput()) === 'active') {
                return;
            }
            usleep(50000);
        }
        throw new RuntimeException('worker_boundary_ready_unacknowledged');
    }

    /** No recovery is allowed merely because a database lease expired. */
    public static function assertStopped(int $runId, bool $science, ?string $testingUnit = null): void
    {
        $unit = 'stateoftheart-'.($science ? 'science' : 'document').'@'.$runId.'.service';
        if ($testingUnit !== null) {
            if (! app()->environment('testing') || preg_match('/\Astateoftheart-ci-[a-f0-9]{24}\.service\z/', $testingUnit) !== 1) {
                throw new RuntimeException('worker_recovery_unit_identity');
            }
            $unit = $testingUnit;
        }
        $show = new Process(['/usr/bin/systemctl', 'show', $unit, '--all', '--no-pager',
            '--property=LoadState,ActiveState,MainPID,ControlGroup']);
        $show->setTimeout(3);
        $show->run();
        $properties = [];
        foreach (explode("\n", $show->getOutput()) as $row) {
            if (str_contains($row, '=')) {
                [$key, $value] = explode('=', $row, 2);
                $properties[$key] = $value;
            }
        }
        $unloadedTestUnit = $testingUnit !== null && ($properties['LoadState'] ?? null) === 'not-found';
        if ((! $show->isSuccessful() && ! $unloadedTestUnit)
            || (! $unloadedTestUnit && ($properties['LoadState'] ?? null) !== 'loaded')
            || ! in_array($properties['ActiveState'] ?? null, ['inactive', 'failed'], true)
            || ($properties['MainPID'] ?? null) !== '0') {
            throw new RuntimeException('worker_recovery_live_or_unknown');
        }
        $group = '/sys/fs/cgroup/system.slice/'.$unit.'/cgroup.procs';
        if (is_file($group) && trim((string) file_get_contents($group)) !== '') {
            throw new RuntimeException('worker_recovery_cgroup_live');
        }
        $prefix = 'sota:'.($science ? 's' : 'd').':'.$runId.':';
        $backends = DB::selectOne('select count(*) as n from pg_stat_activity where left(application_name, ?) = ?',
            [strlen($prefix), $prefix]);
        if ($backends === null || (int) $backends->n !== 0) {
            throw new RuntimeException('worker_recovery_backend_live');
        }
    }

    /** @return array<string, string> */
    public static function parseProperties(string $output): array
    {
        $properties = [];
        foreach (explode("\n", $output) as $line) {
            if ($line === '') {
                continue;
            }
            if (! str_contains($line, '=')) {
                throw new RuntimeException('worker_boundary_property_format');
            }
            [$key, $value] = explode('=', $line, 2);
            if ($key === '' || array_key_exists($key, $properties)) {
                throw new RuntimeException('worker_boundary_property_format');
            }
            $properties[$key] = $value;
        }

        return $properties;
    }

    /** @param array<string, string> $properties
     * @param  array<string, string>  $expected
     */
    public static function assertProperties(array $properties, array $expected): void
    {
        foreach ($expected as $key => $value) {
            if (! array_key_exists($key, $properties) || $properties[$key] !== $value) {
                throw new RuntimeException('worker_boundary_unit_properties:'.$key);
            }
        }
    }

    /** Actual MAINPID process state, not merely the unit configuration.
     * @return array<string, string>
     */
    public static function processSecurity(string $status): array
    {
        $security = [];
        foreach (['CapInh', 'CapBnd', 'CapEff', 'CapPrm', 'CapAmb', 'NoNewPrivs'] as $key) {
            if (preg_match('/^'.$key.':\s*(\S+)[ \t]*$/m', $status, $match) !== 1
                || ($key === 'NoNewPrivs' ? $match[1] !== '1' : preg_match('/\A0{16}\z/', $match[1]) !== 1)) {
                throw new RuntimeException('worker_boundary_process_security:'.$key);
            }
            $security[$key] = $match[1];
        }

        return $security;
    }

    /** systemctl's formatted times, with no infinity or unknown units accepted. */
    public static function timeUsec(string $value): int
    {
        $total = 0;
        foreach (explode(' ', $value) as $part) {
            if (preg_match('/\A(\d+)(us|ms|s|min|h)\z/', $part, $m) !== 1) {
                throw new RuntimeException('worker_boundary_time_format');
            }
            $total += (int) $m[1] * ['us' => 1, 'ms' => 1000, 's' => 1000000, 'min' => 60000000, 'h' => 3600000000][$m[2]];
        }

        return $total;
    }
}
