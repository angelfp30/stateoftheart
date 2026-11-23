<?php

namespace App\Services\FileSearch;

use RuntimeException;

final class FileSearchCoordinationException extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct('File Search coordination: '.$reason.'.');
    }
}
