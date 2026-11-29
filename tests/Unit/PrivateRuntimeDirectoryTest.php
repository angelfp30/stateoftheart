<?php

use App\Support\PrivateRuntimeDirectory;
use Illuminate\Filesystem\LocalFilesystemAdapter;
use Tests\TestCase;

require_once __DIR__.'/../Support/private_runtime_disks.php';
pest()->extend(TestCase::class);

test('shared private directory is reused without requesting a foreign attribute change', function () {
    $root = privateRuntimeRoot();
    try {
        $path = $root.'/shared';
        mkdir($path, 0770);
        $disk = Mockery::mock(LocalFilesystemAdapter::class);
        $disk->shouldReceive('directoryExists')->once()->with('shared')->andReturnTrue();
        $disk->shouldReceive('makeDirectory')->never();
        $disk->shouldReceive('path')->once()->with('shared')->andReturn($path);
        $before = stat($path);
        PrivateRuntimeDirectory::ensure($disk, 'shared');
        clearstatcache(true, $path);
        expect(stat($path)['ino'])->toBe($before['ino'])->and(stat($path)['mode'])->toBe($before['mode']);
    } finally {
        privateRuntimeCleanup($root);
    }
});

test('missing private directory is created with the existing production adapter', function () {
    $previous = umask(0007);
    $root = privateRuntimeRoot();
    try {
        $disk = privateRuntimeDisk('local', $root);
        PrivateRuntimeDirectory::ensure($disk, 'new/private');
        expect($disk->directoryExists('new/private'))->toBeTrue();
        expect($disk->put('new/private/probe', 'synthetic'))->toBeTrue();
        expect($disk->get('new/private/probe'))->toBe('synthetic');
        if (PHP_OS_FAMILY === 'Linux') {
            expect(fileperms($disk->path('new/private')) & 0777)->toBe(0770);
        }
    } finally {
        umask($previous);
        privateRuntimeCleanup($root);
    }
});
