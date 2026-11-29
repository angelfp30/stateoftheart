<?php

namespace App\Support;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\LocalFilesystemAdapter;
use RuntimeException;

/** Shared private directories: creation is allowed; changing another owner's mode is not required. */
final class PrivateRuntimeDirectory
{
    public static function ensure(Filesystem $disk, string $path): void
    {
        if (! $disk instanceof LocalFilesystemAdapter) {
            throw new RuntimeException('Private runtime requires a local disk.');
        }
        if (! $disk->directoryExists($path) && ! $disk->makeDirectory($path)) {
            throw new RuntimeException('Private runtime directory unavailable.');
        }
        $absolute = $disk->path($path);
        clearstatcache(true, $absolute);
        if (! is_dir($absolute) || is_link($absolute)
            || (PHP_OS_FAMILY === 'Linux' && (fileperms($absolute) & 0007) !== 0)) {
            throw new RuntimeException('Private runtime directory is not protected.');
        }
    }
}
