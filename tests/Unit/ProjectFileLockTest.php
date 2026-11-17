<?php

use App\Exceptions\ProjectFilesBusy;
use App\Services\Documents\PrivateDocumentStream;
use App\Services\Documents\ProjectFileLock;
use Symfony\Component\Process\Process;

beforeEach(function () {
    $this->lockDirectory = sys_get_temp_dir().'/f16-lock-'.bin2hex(random_bytes(8));
    mkdir($this->lockDirectory, 0700);
    $this->locks = new ProjectFileLock($this->lockDirectory);
    $this->visitor = function (bool $exclusive, int $project = 1): string {
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/Support/project_file_lock_worker.php', $this->lockDirectory, (string) $project, $exclusive ? 'exclusive' : 'shared']);
        $process->mustRun();

        return $process->getOutput();
    };
});
afterEach(function () {
    foreach (glob($this->lockDirectory.'/*') ?: [] as $file) {
        unlink($file);
    }rmdir($this->lockDirectory);
});
test('independent file readers and writers obey the compatibility matrix', function (bool $holderExclusive, bool $visitorExclusive) {
    $lease = $this->locks->acquire(1, $holderExclusive);
    try {
        expect(($this->visitor)($visitorExclusive))->toBe(! $holderExclusive && ! $visitorExclusive ? 'acquired' : 'blocked')
            ->and(($this->visitor)(true, 2))->toBe('acquired');
    } finally {
        $lease->release();
    }
    expect(($this->visitor)(true))->toBe('acquired');
})->with([[true, true], [true, false], [false, true], [false, false]]);
test('exclusive helpers reuse a held lock without reopening it or permitting another process', function () {
    $this->locks->exclusive(1, function () {
        $this->locks->exclusive(1, function () {
            expect(($this->visitor)(true))->toBe('blocked');
        });
    });
    expect(($this->visitor)(true))->toBe('acquired');
});
test('shared locks cannot be upgraded through a nested exclusive operation', function () {
    $lease = $this->locks->acquire(1, false);
    try {
        expect(fn () => $this->locks->exclusive(1, fn () => null))->toThrow(ProjectFilesBusy::class);
    } finally {
        $lease->release();
    }
});
test('exceptions and disposal release a held file lease', function () {
    expect(fn () => $this->locks->exclusive(1, fn () => throw new RuntimeException('synthetic failure')))->toThrow(RuntimeException::class);
    expect(($this->visitor)(true))->toBe('acquired');
    $lease = $this->locks->acquire(1);
    unset($lease);
    gc_collect_cycles();
    expect(($this->visitor)(true))->toBe('acquired');
});

class F16BrokenReadStream
{
    public mixed $context;

    public static bool $closed = false;

    public function stream_open(string $path, string $mode, int $options, ?string &$opened_path): bool
    {
        return true;
    }

    public function stream_eof(): bool
    {
        return false;
    }

    public function stream_read(int $count): string
    {
        throw new RuntimeException('synthetic read failure');
    }

    public function stream_close(): void
    {
        self::$closed = true;
    }

    public function stream_stat(): array
    {
        return [];
    }
}
test('a transmission read exception closes both the stream and its file lease', function () {
    stream_wrapper_register('f16broken', F16BrokenReadStream::class);
    $lease = $this->locks->acquire(1, false);
    $stream = fopen('f16broken://synthetic', 'rb');
    $download = new PrivateDocumentStream($stream, $lease);
    try {
        expect(fn () => $download->send())->toThrow(RuntimeException::class);
        expect(is_resource($stream))->toBeFalse()->and(F16BrokenReadStream::$closed)->toBeTrue()
            ->and(($this->visitor)(true))->toBe('acquired');
    } finally {
        stream_wrapper_unregister('f16broken');
    }
});
