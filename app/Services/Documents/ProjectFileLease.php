<?php

namespace App\Services\Documents;

final class ProjectFileLease
{
    /** @var resource|null */
    private mixed $stream;

    /** @param resource $stream */
    public function __construct(mixed $stream, private \Closure $released)
    {
        $this->stream = $stream;
    }

    public function release(): void
    {
        if (is_resource($this->stream)) {
            flock($this->stream, LOCK_UN);
            fclose($this->stream);
            $this->stream = null;
            ($this->released)();
        }
    }

    public function __destruct()
    {
        $this->release();
    }
}
