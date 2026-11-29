<?php

use Illuminate\Filesystem\LocalFilesystemAdapter;
use Illuminate\Support\Facades\Storage;

function privateRuntimeRoot(): string
{
    $root = storage_path('framework/testing/private-runtime-'.bin2hex(random_bytes(12)));
    if (! mkdir($root, 0770, true) || (PHP_OS_FAMILY === 'Linux' && (! chgrp($root, posix_getegid()) || ! chmod($root, 02770)))) {
        throw new RuntimeException('Cannot prepare new setgid runtime test root.');
    }

    return $root;
}

function privateRuntimeDisk(string $name, string $root): LocalFilesystemAdapter
{
    // A fresh adapter retains every production option; Storage::fake does not.
    return Storage::build([...config('filesystems.disks.'.$name), 'root' => $root.'/'.$name]);
}

function privateRuntimeCleanup(string $root): void
{
    $prefix = realpath(storage_path('framework/testing')).DIRECTORY_SEPARATOR.'private-runtime-';
    if (! str_starts_with((string) realpath($root), $prefix)) {
        throw new RuntimeException('Invalid isolated runtime test root.');
    }
    app('files')->deleteDirectory($root);
}
