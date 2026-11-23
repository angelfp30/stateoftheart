<?php

namespace App\Services\FileSearch;

use JsonSerializable;

final class UploadSession implements JsonSerializable
{
    private bool $consumed = false;

    public function __construct(
        #[\SensitiveParameter] private readonly string $url,
        public readonly string $store,
        public readonly int $bytes,
        private readonly object $issuer,
    ) {}

    /** @internal Only the issuing gateway may consume this ephemeral capability. */
    public function consume(object $issuer): string
    {
        if ($this->issuer !== $issuer || $this->consumed) {
            throw new FileSearchException(FileSearchFailure::Validation);
        }
        $this->consumed = true;

        return $this->url;
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['store' => $this->store, 'bytes' => $this->bytes, 'consumed' => $this->consumed];
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->__debugInfo();
    }

    /** @return never */
    public function __serialize(): array
    {
        throw new FileSearchException(FileSearchFailure::Validation);
    }

    public function __clone(): void
    {
        throw new FileSearchException(FileSearchFailure::Validation);
    }
}
