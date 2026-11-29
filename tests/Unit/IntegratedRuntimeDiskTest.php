<?php

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

require_once __DIR__.'/../Support/integrated_trial_fixtures.php';
pest()->extend(TestCase::class);

test('integrated fixtures share fresh private resources without losing disk visibility', function () {
    $previous = umask(0007);
    try {
        integratedConfigure();
        foreach (['documents', 'local', 'scientific_products'] as $name) {
            $disk = Storage::disk($name);
            $options = $disk->getConfig();
            expect($options['visibility'] ?? null)->toBe('private', $name)
                ->and($options['directory_visibility'] ?? null)->toBe('private', $name)
                ->and($options['permissions'] ?? null)->toBe(config('filesystems.disks.'.$name.'.permissions'), $name);
            // Fresh nested paths also catch an inaccessible intermediate directory.
            $path = 'runtime-regression-'.bin2hex(random_bytes(8)).'/nested';
            expect($disk->makeDirectory($path))->toBeTrue();
            expect($disk->put($path.'/probe', 'synthetic-shared-resource'))->toBeTrue();
            expect($disk->get($path.'/probe'))->toBe('synthetic-shared-resource');
            if (PHP_OS_FAMILY === 'Linux') {
                clearstatcache();
                expect(fileperms($disk->path($path.'/probe')) & 0777)->toBe(0660, $name);
                foreach ([$path, dirname($path)] as $directory) {
                    expect(fileperms($disk->path($directory)) & 0777)->toBe(0770, $name.' ancestor '.$directory);
                    expect(filegroup($disk->path($directory)))->toBe(posix_getegid(), $name);
                }
            }
        }
    } finally {
        umask($previous);
        Date::setTestNow(null);
        Carbon::setTestNow(null);
    }
});
