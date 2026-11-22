<?php

namespace App\Services\Gemini;

use RuntimeException;

final class GeminiRequestException extends RuntimeException
{
    /** @param array<string, int|float|string|null> $diagnostic */
    public function __construct(string $message, public readonly array $diagnostic)
    {
        // Never attach the original exception, request, headers or response body.
        parent::__construct($message);
    }
}
