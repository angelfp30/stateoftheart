<?php

namespace App\Services\Analysis;

use LogicException;

final class ScientificFailure extends LogicException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
