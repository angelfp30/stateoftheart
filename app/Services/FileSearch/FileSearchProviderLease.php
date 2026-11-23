<?php

namespace App\Services\FileSearch;

final class FileSearchProviderLease
{
    /** @var resource|null */
    private mixed $stream;

    /** @param resource $stream */
    public function __construct(
        #[\SensitiveParameter] mixed $stream,
        private readonly string $key,
        private readonly object $issuer,
        private readonly \Closure $released,
    ) {
        $this->stream = $stream;
    }

    public function belongsTo(string $key, object $issuer): bool
    {
        return is_resource($this->stream) && $this->key === $key && $this->issuer === $issuer;
    }

    public function release(): void
    {
        if (is_resource($this->stream)) {
            @flock($this->stream, LOCK_UN);
            fclose($this->stream);
            $this->stream = null;
            ($this->released)();
        }
    }

    public function __destruct()
    {
        $this->release();
    }

    private function __clone() {}

    /** @return array<string, never> */
    public function __serialize(): array
    {
        throw new FileSearchCoordinationException('local_handle_not_serializable');
    }

    /** @return array<string, never> */
    public function __debugInfo(): array
    {
        return [];
    }
}
