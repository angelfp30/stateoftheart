<?php

namespace App\Services\FileSearch;

final class ResourceNames
{
    public static function store(mixed $name): bool
    {
        return is_string($name) && preg_match('~\AfileSearchStores/[a-z0-9-]{1,40}\z~', $name) === 1;
    }

    public static function document(mixed $name, string $store): bool
    {
        return self::store($store) && is_string($name)
            && preg_match('~\A'.preg_quote($store, '~').'/documents/[a-z0-9](?:[a-z0-9-]{0,38}[a-z0-9])?\z~', $name) === 1;
    }

    public static function operation(mixed $name, string $store): bool
    {
        return self::store($store) && is_string($name)
            && preg_match('~\A'.preg_quote($store, '~').'/(?:upload/)?operations/[a-zA-Z0-9_-]{1,128}\z~', $name) === 1;
    }
}
