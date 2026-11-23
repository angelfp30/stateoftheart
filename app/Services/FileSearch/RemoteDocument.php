<?php

namespace App\Services\FileSearch;

final readonly class RemoteDocument
{
    public function __construct(public string $name, public string $providerState) {}
}
