<?php

use Tests\TestCase;

require_once __DIR__.'/../Support/private_runtime_disks.php';
pest()->extend(TestCase::class);

test('private runtime adapters retain production visibility and new writes', function (string $name) {
    $previous = umask(0007);
    $root = null;
    try {
        $root = privateRuntimeRoot();
        $disk = privateRuntimeDisk($name, $root);
        $config = $disk->getConfig();
        expect($config['visibility'])->toBe('private')->and($config['directory_visibility'])->toBe('private')
            ->and($config['permissions']['file']['private'])->toBe(0660)
            ->and($config['permissions']['dir']['private'])->toBe(0770);
        expect($disk->put('fresh/probe', 'synthetic'))->toBeTrue()->and($disk->get('fresh/probe'))->toBe('synthetic');
        if (PHP_OS_FAMILY === 'Linux') {
            clearstatcache();
            expect(fileperms($disk->path('fresh/probe')) & 0777)->toBe(0660)
                ->and(fileperms($disk->path('fresh')) & 0777)->toBe(0770);
        }
    } finally {
        umask($previous);
        if ($root !== null) {
            privateRuntimeCleanup($root);
        }
    }
})->with(['documents', 'local', 'scientific_products']);
