<?php

namespace App\Services\Gemini;

use Illuminate\Support\Str;
use RuntimeException;

final class ProbeHttpPacer
{
    /** @var resource|null */
    private $lock = null;

    private string $path;

    public function __construct(private ProbeClock $clock) {}

    public function begin(int $timeout, ?float $deadline = null): int
    {
        $root = (string) config('gemini.root');
        $this->path = $root.'/http-rate.json';
        if (is_link($root) || is_link($this->path) || is_link($root.'/http-rate.lock')) {
            throw new RuntimeException('Linked HTTP pacing files are forbidden.');
        }
        $lock = fopen($root.'/http-rate.lock', 'c+b');
        if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
            if (is_resource($lock)) {
                fclose($lock);
            }
            throw new RuntimeException('Another local probe holds the provider pacing lock.');
        }
        $this->lock = $lock;
        $state = is_file($this->path) ? json_decode((string) file_get_contents($this->path), true) : null;
        if (is_file($this->path) && (! is_array($state) || ! is_numeric($state['next_allowed_at'] ?? null))) {
            throw new RuntimeException('Invalid HTTP pacing journal; requests blocked.');
        }
        // A legacy run has no timing history. Establish a quiet interval before its first request.
        $next = $state['next_allowed_at'] ?? $this->clock->now() + 20;
        while (($wait = $next - $this->clock->now()) > 0) {
            if ($deadline !== null && $this->clock->monotonic() + $wait + 1 >= $deadline) {
                throw new RuntimeException('Monitoring window cannot accommodate the HTTP pacing wait.');
            }
            $this->clock->sleep(min(20, $wait));
        }
        if ($deadline !== null) {
            $remaining = (int) floor($deadline - $this->clock->monotonic());
            if ($remaining < 1) {
                throw new RuntimeException('Monitoring window exhausted before HTTP request.');
            }
            $timeout = min($timeout, $remaining);
        }
        // If interrupted before finish(), retain the maximum request duration plus quiet interval.
        $this->save(['next_allowed_at' => $this->clock->now() + $timeout + 20]);

        return $timeout;
    }

    public function finish(): void
    {
        $this->save(['next_allowed_at' => $this->clock->now() + 20]);
        $this->release();
    }

    /** @param array{next_allowed_at: float} $state */
    private function save(array $state): void
    {
        $temp = $this->path.'.'.Str::random(12).'.tmp';
        if (file_put_contents($temp, json_encode($state, JSON_THROW_ON_ERROR), LOCK_EX) === false || ! rename($temp, $this->path)) {
            throw new RuntimeException('Cannot persist HTTP pacing; requests blocked.');
        }
    }

    public function release(): void
    {
        if (is_resource($this->lock)) {
            flock($this->lock, LOCK_UN);
            fclose($this->lock);
        }
        $this->lock = null;
    }

    public function __destruct()
    {
        $this->release();
    }
}
