<?php

namespace Tests\Support;

use RuntimeException;
use Symfony\Component\Process\Process;

/** External observer/cleanup for tests only; never enforces the measured timeout. */
final class LinuxFileSearchProcess
{
    public readonly Process $process;

    private bool $cleaned = false;

    public function __construct(string $descriptor, string $mode, public readonly string $marker)
    {
        $this->process = new Process(['setsid', PHP_BINARY, __DIR__.'/file_search_linux_worker.php', $descriptor, $mode, $marker],
            dirname(__DIR__, 2), ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql',
                'DB_DATABASE' => 'stateoftheart_testing', 'DB_URL' => '', 'GEMINI_API_KEY' => '',
                'GEMINI_PROBE_ALLOW_REAL' => 'false']);
        $this->process->setTimeout(null);
        $this->process->start();
    }

    /** @return list<array<string, mixed>> */
    public function events(): array
    {
        clearstatcache(true, $this->marker);
        if (! is_file($this->marker)) {
            return [];
        }
        $lines = explode("\n", file_get_contents($this->marker));
        array_pop($lines); // Ignore a partially written final row.

        return array_map(static fn ($line) => json_decode($line, true, 32, JSON_THROW_ON_ERROR), $lines);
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
    public function awaitEvent(string $event, float $seconds = 20): array
    {
        if (! self::waitUntil(fn () => $this->event($event) !== null, $seconds)) {
            throw new RuntimeException('Missing operational event: '.$event.'; observed: '.
                json_encode($this->events(), JSON_THROW_ON_ERROR));
        }

        return $this->event($event);
    }

    /** @return list<array{pid: int, state: string, group: int}> */
    public function members(): array
    {
        $boot = $this->event('boot');
        if ($boot === null) {
            return [];
        }
        $members = [];
        foreach (glob('/proc/[0-9]*/stat') as $path) {
            $stat = @file_get_contents($path);
            if ($stat === false) {
                continue;
            }
            $fields = explode(' ', substr($stat, strrpos($stat, ')') + 2));
            if ((int) $fields[2] === $boot['group']) {
                $members[] = ['pid' => (int) basename(dirname($path)), 'state' => $fields[0], 'group' => (int) $fields[2]];
            }
        }

        return $members;
    }

    /** Zombies are reported separately: dead, possibly not yet reaped by init. */
    public function liveMembers(): array
    {
        return array_values(array_filter($this->members(), static fn ($member) => ! in_array($member['state'], ['Z', 'X'], true)));
    }

    /** Cleanup occurs after observation; its signal must never count as daemon termination. */
    public function killAndConfirm(): void
    {
        if ($this->cleaned) {
            return;
        }
        $boot = $this->event('boot');
        if ($boot !== null) {
            if ($boot['group'] !== $boot['pid'] || $boot['session'] !== $boot['pid']
                || $boot['group'] === posix_getpgrp()) {
                throw new RuntimeException('Refusing to signal a non-isolated test group.');
            }
            posix_kill(-$boot['group'], SIGKILL);
        } elseif ($this->process->isRunning()) {
            $this->process->signal(SIGKILL);
        }
        if (! self::waitUntil(fn () => ! $this->process->isRunning() && $this->liveMembers() === [], 10)) {
            throw new RuntimeException('Test process group is still executable; recovery is forbidden.');
        }
        $this->cleaned = true;
    }
}
