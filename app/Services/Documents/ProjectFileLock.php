<?php

namespace App\Services\Documents;

use App\Exceptions\ProjectFilesBusy;
use RuntimeException;

final class ProjectFileLock
{
    /** @var array<string, int> */
    private static array $held = [];

    private string $directory;

    public function __construct(?string $directory = null)
    {
        $this->directory = $directory ?? storage_path(app()->environment('testing')
            ? 'framework/testing/document-locks' : 'app/private/document-locks');
    }

    private function key(int $project): string
    {
        return $this->directory.'/project-'.$project.'.lock';
    }

    public function acquire(int $project, bool $exclusive = true): ProjectFileLease
    {
        if ($project < 1) {
            throw new RuntimeException('Invalid project lock.');
        }
        $key = $this->key($project);
        if (isset(self::$held[$key])) {
            throw new ProjectFilesBusy('Otra operación está utilizando los archivos del proyecto. Reintenta cuando termine.');
        }
        if (! is_dir($this->directory) && ! @mkdir($this->directory, 0700, true) && ! is_dir($this->directory)) {
            throw new RuntimeException('Private file coordination is unavailable.');
        }
        $stream = @fopen($key, 'c+b');
        if ($stream === false) {
            throw new RuntimeException('Private file coordination is unavailable.');
        }
        $mode = $exclusive ? LOCK_EX : LOCK_SH;
        if (! flock($stream, $mode | LOCK_NB)) {
            fclose($stream);
            throw new ProjectFilesBusy('Otra operación está utilizando los archivos del proyecto. Reintenta cuando termine.');
        }
        self::$held[$key] = $mode;

        return new ProjectFileLease($stream, static function () use ($key): void {
            unset(self::$held[$key]);
        });
    }

    /** @template T
     * @param  callable(): T  $operation
     * @return T
     */
    public function exclusive(int $project, callable $operation): mixed
    {
        $key = $this->key($project);
        // A nested helper reuses the already held exclusive lock; never opens it twice.
        if ((self::$held[$key] ?? null) === LOCK_EX) {
            return $operation();
        }
        $lease = $this->acquire($project);
        try {
            return $operation();
        } finally {
            $lease->release();
        }
    }
}
