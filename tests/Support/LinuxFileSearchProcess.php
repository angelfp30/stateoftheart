<?php

namespace Tests\Support;

use App\Services\Operations\SystemdWorkerBoundary;
use RuntimeException;
use Symfony\Component\Process\Process;

/** Test-only observer. PID 1 enforces the production boundary, not this helper. */
final class LinuxFileSearchProcess
{
    public readonly Process $process;

    private bool $cleaned = false;

    public readonly string $unit;

    public readonly string $cgroup;

    public ?string $evidencePath = null;

    public function __construct(string $descriptor, string $mode, public readonly string $marker)
    {
        if (PHP_OS_FAMILY !== 'Linux' || ! app()->environment('testing')) {
            throw new RuntimeException('Disposable Linux CI only.');
        }
        $this->unit = 'stateoftheart-ci-'.bin2hex(random_bytes(12)).'.service';
        $this->cgroup = '/sys/fs/cgroup/system.slice/'.$this->unit;
        $fixture = json_decode(file_get_contents($descriptor), true, 32, JSON_THROW_ON_ERROR);
        $science = $fixture['science'] ?? false;
        $user = 'stateoftheart-worker';
        if (posix_getpwnam($user) === false || posix_getpwnam($user)['uid'] === posix_geteuid()) {
            throw new RuntimeException('A distinct no-login CI worker must be prepared.');
        }
        // Only the observer may replace authority/descriptor files or the containing directory.
        // The worker can append the exact journal and marker, not replace them.
        if (! chmod(dirname($descriptor), 02750)
            || ! chmod($descriptor, 0640) || ! chmod($fixture['prefix'].'.json', 0640)
            || ! chmod($fixture['prefix'].'.jsonl', 0660)
            || file_put_contents($marker, '') !== 0 || ! chmod($marker, 0660)) {
            throw new RuntimeException('Cannot protect CI authority and runtime journal.');
        }
        // Only a disposable GitHub runner may launch these test services.
        // No inherited credentials are forwarded. The fixture loads .env.testing.
        $args = ['sudo', '-n', '/usr/bin/systemd-run', '--quiet', '--wait', '--pipe',
            '--unit='.$this->unit, '--service-type=notify',
            '--property=User='.$user, '--property=Group='.(string) posix_getegid(),
            '--property=SupplementaryGroups=', '--property=WorkingDirectory='.dirname(__DIR__, 2),
            '--property=NotifyAccess=main', '--property=KillMode=control-group',
            '--property=WatchdogSec='.($science ? '150s' : '90s'),
            '--property=WatchdogSignal=SIGKILL', '--property=KillSignal=SIGKILL',
            '--property=FinalKillSignal=SIGKILL', '--property=SendSIGKILL=yes',
            '--property=TimeoutStartSec=20s', '--property=TimeoutStopSec=1s',
            '--property=TimeoutAbortSec=1s', '--property=Restart=no',
            '--property=RuntimeMaxSec='.($science ? '3600s' : '10800s'),
            '--property=NoNewPrivileges=yes', '--property=ProtectSystem=strict',
            '--property=ProtectControlGroups=yes', '--property=Delegate=no',
            '--property=CapabilityBoundingSet=', '--property=AmbientCapabilities=', '--property=UMask=0007',
            '--property=ReadOnlyPaths='.dirname($descriptor),
            '--property=ReadWritePaths='.dirname(__DIR__, 2).'/storage '.$fixture['prefix'].'.jsonl '.$marker];
        $environment = ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql',
            'DB_DATABASE' => 'stateoftheart_testing', 'DB_URL' => '',
            'DB_HOST' => '127.0.0.1', 'DB_PORT' => '5432', 'DB_USERNAME' => 'postgres',
            'GEMINI_API_KEY' => '', 'GEMINI_PROBE_ALLOW_REAL' => 'false',
            'STATEOFTHEART_PG_CHECK_MS' => str_contains($mode, 'no-poll') ? '0' : '250'];
        foreach ($environment as $key => $value) {
            $args[] = '--setenv='.$key.'='.$value;
        }
        $this->process = new Process([...$args, PHP_BINARY, __DIR__.'/file_search_linux_worker.php',
            $descriptor, $mode, $marker], dirname(__DIR__, 2));
        $this->process->setTimeout(null);
        $this->process->start();
    }

    /** @return list<array<string, mixed>> */
    public function events(): array
    {
        clearstatcache(true, $this->marker);
        try {
            $bytes = is_file($this->marker) ? @file_get_contents($this->marker) : '';
        } catch (\Throwable) {
            $bytes = false;
        }
        $lines = explode("\n", $bytes === false ? '' : $bytes);
        array_pop($lines); // Ignore a partially written final row.

        $rows = $bytes === false ? [['event' => 'diagnostic_marker_unreadable']] : [];
        foreach ($lines as $line) {
            $row = json_decode($line, true);
            if (is_array($row) && isset($row['event'])) {
                $rows[] = $row;
            } else {
                $rows[] = ['event' => 'diagnostic_marker_corrupt'];
            }
        }
        if (isset($this->process)) {
            foreach (explode("\n", $this->process->getErrorOutput()) as $line) {
                foreach (['SOTA_JOB_EXCEPTION ' => 'job_exception', 'SOTA_BOOT_FAILURE ' => 'fixture_error'] as $prefix => $event) {
                    if (str_starts_with($line, $prefix)) {
                        $row = json_decode(substr($line, strlen($prefix)), true);
                        if (is_array($row) && ($row['event'] ?? null) === $event) {
                            $rows[] = $row;
                        }
                    }
                }
            }
        }

        return $rows;
    }

    /** @return array<string, mixed>|null */
    public function event(string $event): ?array
    {
        foreach ($this->events() as $row) {
            if ($row['event'] === $event) {
                return $row;
            }
        }

        return null;
    }

    public static function waitUntil(callable $condition, float $seconds): bool
    {
        $until = hrtime(true) / 1e9 + $seconds;
        do {
            if ($condition()) {
                return true;
            }
            usleep(10000);
        } while (hrtime(true) / 1e9 < $until);

        return (bool) $condition();
    }

    /** @return array<string, mixed> */
    public function awaitEvent(string $event, float $seconds = 20, bool $failOnJobException = false): array
    {
        if (! self::waitUntil(function () use ($event, $failOnJobException): bool {
            $error = $this->event('fixture_error');
            if ($event !== 'fixture_error' && $error !== null) {
                $this->preserveDiagnostics();
                throw new RuntimeException('Terminal fixture error awaiting '.$event.'; observed: '.
                    json_encode($this->events(), JSON_THROW_ON_ERROR));
            }
            if ($this->event('diagnostic_marker_corrupt') !== null || $this->event('diagnostic_marker_unreadable') !== null) {
                $this->preserveDiagnostics();
                throw new RuntimeException('Diagnostic marker failed awaiting '.$event.'; observed: '.
                    json_encode($this->events(), JSON_THROW_ON_ERROR));
            }
            if ($this->event($event) !== null) {
                return true;
            }
            if ($failOnJobException && $this->event('job_exception') !== null) {
                $this->preserveDiagnostics();
                throw new RuntimeException('Job exception awaiting '.$event.'; observed: '.
                    json_encode($this->events(), JSON_THROW_ON_ERROR));
            }
            if (! $this->process->isRunning()) {
                // Re-read after exit to include the final complete marker row.
                if ($this->event($event) !== null) {
                    return true;
                }
                $this->preserveDiagnostics();
                throw new RuntimeException('Worker exited awaiting '.$event.'; exit='.$this->process->getExitCode().
                    '; observed: '.json_encode($this->events(), JSON_THROW_ON_ERROR));
            }

            return false;
        }, $seconds)) {
            $this->preserveDiagnostics();
            throw new RuntimeException('Missing operational event: '.$event.'; observed: '.
                json_encode($this->events(), JSON_THROW_ON_ERROR));
        }

        return $this->event($event);
    }

    /** Export even if the assertion fails or the daemon reports exit zero. */
    public function preserveDiagnostics(?string $destination = null): bool
    {
        $events = $this->events();
        $names = array_column($events, 'event');
        $exceptions = array_values(array_filter($events, fn ($row) => $row['event'] === 'job_exception'));
        $unit = null;
        if (PHP_OS_FAMILY === 'Linux' && isset($this->unit, $this->process) && ! $this->process->isRunning()) {
            try {
                $unit = $this->properties();
            } catch (\Throwable $error) {
                $unit = ['query_failed' => LinuxWorkerDiagnostics::exception($error)];
            }
        }
        $record = ['scenario' => 'worker-diagnostics', 'events' => $names, 'exceptions' => $exceptions,
            'fixture_failures' => array_values(array_filter($events, fn ($row) => $row['event'] === 'fixture_error')),
            'startup_failures' => array_values(array_filter($events, fn ($row) => $row['event'] === 'fixture_error' && isset($row['exception']))),
            'unit_result' => $unit, 'unit_name' => isset($this->unit) ? $this->unit : null,
            'http_seen' => in_array('http', $names, true),
            'processed_seen' => in_array('processed', $names, true),
            'diagnostic_target' => $this->event('diagnostic_target'),
            'exit_code' => $this->event('exit')['code'] ?? (isset($this->process) ? $this->process->getExitCode() : null),
            'boundary' => array_intersect_key($this->event('options')['unit']['all'] ?? [],
                array_flip(['MainPID', 'InvocationID', 'ProtectSystem', 'ReadOnlyPaths', 'ReadWritePaths'])),
            'transport' => 'http_fake', 'linux_approved' => false];

        return LinuxWorkerDiagnostics::persist($record, $destination ?? $this->evidencePath
            ?? dirname(__DIR__, 2).'/storage/framework/testing/linux-operational/observations.jsonl');
    }

    /** @return array<string, string> */
    public function properties(): array
    {
        $show = new Process(['/usr/bin/systemctl', 'show', $this->unit, '--all', '--no-pager',
            '--property=Result,ExecMainStatus,ExecMainCode,ActiveState,MainPID,InvocationID']);
        $show->setTimeout(3);
        $show->mustRun();

        return SystemdWorkerBoundary::parseProperties($show->getOutput());
    }

    /** @return list<array{pid: int, state: string, group: int}> */
    public function members(): array
    {
        $members = [];
        $paths = is_dir($this->cgroup) ? [$this->cgroup.'/cgroup.procs'] : [];
        foreach ($paths as $path) {
            foreach (preg_split('/\s+/', trim((string) @file_get_contents($path))) as $pid) {
                if (! ctype_digit($pid)) {
                    continue;
                }
                $stat = @file_get_contents('/proc/'.$pid.'/stat');
                if ($stat === false) {
                    continue;
                }
                $fields = explode(' ', substr($stat, strrpos($stat, ')') + 2));
                $members[] = ['pid' => (int) $pid, 'state' => $fields[0], 'group' => (int) $fields[2]];
            }
        }

        return $members;
    }

    public function rootRunning(): bool
    {
        $boot = $this->event('boot');
        if ($boot === null) {
            return $this->process->isRunning();
        }
        $stat = @file_get_contents('/proc/'.$boot['pid'].'/stat');
        if ($stat === false) {
            return false;
        }
        $fields = explode(' ', substr($stat, strrpos($stat, ')') + 2));

        return $fields[19] === $boot['start_ticks'] && ! in_array($fields[0], ['Z', 'X'], true);
    }

    /** Zombies are reported separately: dead, possibly not yet reaped by init. */
    public function liveMembers(): array
    {
        return array_values(array_filter($this->members(), static fn ($member) => ! in_array($member['state'], ['Z', 'X'], true)));
    }

    /** Cleanup occurs after observation; its signal must never count as daemon termination. */
    public function killAndConfirm(): void
    {
        try {
            $this->stopAndConfirm();
        } finally {
            $this->preserveDiagnostics();
        }
    }

    private function stopAndConfirm(): void
    {
        if ($this->cleaned) {
            return;
        }
        $stop = new Process(['sudo', '-n', '/usr/bin/systemctl', 'stop', $this->unit]);
        $stop->setTimeout(10);
        $stop->run();
        if (! self::waitUntil(fn () => ! $this->rootRunning() && $this->liveMembers() === [], 10)) {
            throw new RuntimeException('Test cgroup is still executable; recovery is forbidden.');
        }
        $reset = new Process(['sudo', '-n', '/usr/bin/systemctl', 'reset-failed', $this->unit]);
        $reset->setTimeout(3);
        $reset->run();
        $this->cleaned = true;
    }
}
