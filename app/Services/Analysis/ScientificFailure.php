<?php

namespace App\Services\Analysis;

use LogicException;

final class ScientificFailure extends LogicException
{
    /** @param array<string,int|string|null> $diagnostic */
    public function __construct(public readonly string $reason, public readonly array $diagnostic = [])
    {
        parent::__construct($reason);
    }
}
