<?php

namespace App\Services\Documents;

use RuntimeException;
use Symfony\Component\Process\Process;

/** Linux utilities only. A native child cannot fork and has its own kernel limits. */
class BoundedPdfProcess
{
    /** @param list<string> $arguments
     * @return array{stdout:string,stderr:string}
     */
    public function run(string $executable, array $arguments, float $deadline, int $maxOutput): array
    {
        if (PHP_OS_FAMILY !== 'Linux' || PHP_SAPI !== 'cli' || ! function_exists('posix_geteuid')
            || posix_geteuid() === 0 || ! function_exists('posix_kill') || $maxOutput < 1) {
            throw new RuntimeException('poppler_platform');
        }
        $status = @file_get_contents('/proc/self/status');
        $uid = posix_geteuid();
        if ($status === false || preg_match('/^Uid:\s+'.$uid.'\s+'.$uid.'\s+'.$uid.'\s+'.$uid.'$/m', $status) !== 1) {
            throw new RuntimeException('poppler_platform');
        }
        foreach (['CapInh', 'CapEff', 'CapPrm', 'CapAmb'] as $capability) {
            if (preg_match('/^'.$capability.':\s+0+$/m', $status) !== 1) {
                throw new RuntimeException('poppler_platform');
            }
        }
        $remaining = $deadline - hrtime(true) / 1e9;
        if (! is_finite($remaining) || $remaining < 0.1 || $remaining > 14) {
            throw new RuntimeException('poppler_timeout');
        }
        if ($maxOutput > 16777216) {
            throw new RuntimeException('poppler_output_limit');
        }
        foreach (['/usr/bin/timeout', '/usr/bin/setpriv', '/usr/bin/prlimit', $executable] as $path) {
            $this->trusted($path);
        }
        $remaining = $deadline - hrtime(true) / 1e9;
        if ($remaining < 0.1) {
            throw new RuntimeException('poppler_timeout');
        }
        // No shell. timeout owns an independent process-group deadline, even if PHP dies.
        // nproc=1 forbids native fork/clone; non-root, zero capabilities and NNP prevent bypass.
        $argv = ['/usr/bin/timeout', '--signal=KILL', '--kill-after=1s', number_format($remaining, 3, '.', '').'s',
            '/usr/bin/setpriv', '--no-new-privs', '/usr/bin/prlimit', '--as=134217728:134217728',
            '--nproc=1:1', '--core=0:0', '--cpu='.max(1, (int) ceil($remaining)).':'.max(1, (int) ceil($remaining)),
            '--fsize='.$maxOutput.':'.$maxOutput, '--', $executable, ...$arguments];
        $environment = array_fill_keys(array_unique([...array_keys(getenv()), ...array_keys($_ENV), ...array_keys($_SERVER)]), false);
        $environment['LC_ALL'] = 'C';
        $environment['PATH'] = '/usr/bin:/bin';
        $process = new class($argv, env: $environment, timeout: null) extends Process
        {
            protected function isSigchildEnabled(): bool
            {
                if (parent::isSigchildEnabled()) {
                    throw new RuntimeException('poppler_platform');
                }

                return false;
            }
        };
        $process->disableOutput();
        $stdout = $stderr = '';
        $pid = null;
        $overflow = false;
        try {
            $process->start(function (string $type, string $buffer) use (&$stdout, &$stderr, &$overflow, $maxOutput): void {
                if (strlen($stdout) + strlen($stderr) + strlen($buffer) > $maxOutput) {
                    $overflow = true;

                    return;
                }
                if ($type === Process::OUT) {
                    $stdout .= $buffer;
                } else {
                    $stderr .= $buffer;
                }
            });
            $pid = $process->getPid();
            while ($process->isRunning()) {
                if ($overflow) {
                    throw new RuntimeException('poppler_output_limit');
                }
                if (hrtime(true) / 1e9 >= $deadline) {
                    throw new RuntimeException('poppler_timeout');
                }
                usleep(1000);
            }
            if ($overflow) {
                throw new RuntimeException('poppler_output_limit');
            }
            if ($process->getExitCode() !== 0) {
                throw new RuntimeException('poppler_process_failed');
            }

            return ['stdout' => $stdout, 'stderr' => $stderr];
        } finally {
            // GNU timeout makes its PGID equal to its PID before spawning the limited child.
            // Kill any remaining group before return, including on output/error callbacks.
            if ($pid !== null) {
                @posix_kill(-$pid, 9);
            }
            if ($process->isRunning()) {
                $process->stop(0, 9);
            }
        }
    }

    private function trusted(string $path): void
    {
        if (! str_starts_with($path, '/usr/bin/') || realpath($path) !== $path || ! is_file($path) || ! is_executable($path)) {
            throw new RuntimeException('poppler_binary_unavailable');
        }
        foreach ([$path, '/usr/bin', '/usr', '/'] as $item) {
            $stat = @lstat($item);
            if ($stat === false || $stat['uid'] !== 0 || ($stat['mode'] & 06022) !== 0 || is_link($item)) {
                throw new RuntimeException('poppler_binary_untrusted');
            }
        }
    }
}
