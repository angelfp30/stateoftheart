<?php

namespace App\Services\FileSearch;

final readonly class RemoteOperation
{
    public function __construct(
        public string $name,
        public bool $done,
        public ?string $documentName = null,
        public ?int $errorCode = null,
        public bool $donePresent = true,
    ) {}
}
