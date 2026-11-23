<?php

namespace App\Services\FileSearch;

use RuntimeException;

final class FileSearchException extends RuntimeException
{
    public function __construct(
        public readonly FileSearchFailure $failure,
        public readonly bool $outcomeUncertain = false,
        public readonly ?int $httpStatus = null,
        public readonly ?string $providerStatus = null,
        public readonly ?int $retryAfterSeconds = null,
    ) {
        // No original exception, body, URL, request, credentials or provider message.
        parent::__construct('File Search: '.$failure->value.($outcomeUncertain ? '; remote outcome uncertain.' : '.'));
    }
}
