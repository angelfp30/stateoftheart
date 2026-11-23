<?php

namespace App\Services\FileSearch;

/** @template T of RemoteStore|RemoteDocument */
final readonly class RemotePage
{
    /** @param list<T> $items */
    public function __construct(public array $items, public ?string $nextPageToken) {}
}
