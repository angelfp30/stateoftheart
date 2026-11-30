<?php

use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Foundation\Application;

require dirname(__DIR__).'/vendor/autoload.php';
try {
    if (PHP_OS_FAMILY !== 'Linux' || getenv('APP_ENV') !== 'testing' || posix_geteuid() === 0) {
        throw new RuntimeException('isolated_unprivileged_linux_testing_required');
    }
    $app = new Application(dirname(__DIR__)); // Paths only; no kernel/dotenv bootstrap or application DB.
    $mode = $argv[1] ?? '';
    $root = realpath($argv[2] ?? '');
    $parent = realpath($app->storagePath('framework/testing'));
    $prefix = $parent.'/private-runtime-';
    if ($parent === false || $root === false || ! str_starts_with($root, $prefix) || ! preg_match('/\A[a-f0-9]{24}\z/', substr($root, strlen($prefix)))
        || ! in_array($mode, ['web', 'verify'], true)) {
        throw new RuntimeException('isolated_path_or_mode');
    }
    $names = ['documents', 'local', 'scientific_products'];
    // LocalFilesystemAdapter eagerly creates its root. Validate EVERY target
    // before constructing ANY adapter, including in verify mode.
    foreach ([...$names, 'configuration.json'] as $name) {
        $path = $root.'/'.$name;
        if ($mode === 'web' && (file_exists($path) || is_link($path))) {
            throw new RuntimeException('synthetic_output_exists');
        }
        if ($mode === 'verify' && (is_link($path) || realpath($path) !== $path
            || ($name === 'configuration.json' ? ! is_file($path) : ! is_dir($path)))) {
            throw new RuntimeException('synthetic_input_missing_or_unsafe');
        }
    }
    if ($mode === 'verify') {
        foreach ($names as $name) {
            $required = ['web', 'worker', 'web/probe', 'web/shared.lock', 'web/exclusive', 'worker/probe'];
            if ($name === 'scientific_products') {
                $required = [...$required, 'web/manifest.enc', 'worker/runtime.docx'];
                if (file_exists($root.'/'.$name.'/web/manifest.pending') || is_link($root.'/'.$name.'/web/manifest.pending')) {
                    throw new RuntimeException('synthetic_verification_output_exists');
                }
            }
            foreach ($required as $relative) {
                $path = $root.'/'.$name.'/'.$relative;
                if (is_link($path) || realpath($path) !== $path
                    || (in_array($relative, ['web', 'worker'], true) ? ! is_dir($path) : ! is_file($path))) {
                    throw new RuntimeException('synthetic_input_missing_or_unsafe');
                }
            }
        }
    }
    $configuration = require dirname(__DIR__).'/config/filesystems.php';
    $manager = new FilesystemManager($app);
    $descriptors = [];
    foreach ($names as $name) {
        $config = [...$configuration['disks'][$name], 'root' => $root.'/'.$name, 'throw' => true];
        $disk = $manager->createLocalDriver($config, $name);
        if ($mode === 'web') {
            $disk->put('web/probe', 'web');
            $disk->put('web/shared.lock', '');
            if ($name === 'scientific_products') {
                $disk->put('web/manifest.enc', 'web-initial');
            }
            $descriptors[$name] = $config;
        } else {
            if ($disk->get('web/probe') !== 'partial-write-before-chmod'
                || $disk->get('worker/probe') !== 'worker-own-rewrite' || $disk->get('web/exclusive') !== 'immutable-synthetic') {
                throw new RuntimeException('cross_read_or_exclusive_publication');
            }
            $path = $disk->path('worker/probe');
            if (fileowner($path) === posix_geteuid() || filegroup($path) !== filegroup($root)
                || (fileperms($path) & 0777) !== 0660 || (fileperms(dirname($path)) & 02777) !== 02770) {
                throw new RuntimeException('effective_identity_or_modes');
            }
            // Original owner restores only the deliberately corrupted synthetic sentinel.
            $disk->put('web/probe', 'web-restored');
            if ($name === 'scientific_products') {
                if ($disk->get('web/manifest.enc') !== 'worker-atomic' || ! str_starts_with($disk->get('worker/runtime.docx'), 'PK')
                    || (fileperms($disk->path('worker/runtime.docx')) & 0777) !== 0660
                    || filegroup($disk->path('worker/runtime.docx')) !== filegroup($root)
                    || fileowner($disk->path('worker/runtime.docx')) !== fileowner($path)) {
                    throw new RuntimeException('worker_private_products');
                }
                $disk->put('web/manifest.pending', 'web-atomic');
                $disk->move('web/manifest.pending', 'web/manifest.enc');
                if (file_get_contents($disk->path('web/manifest.enc')) !== 'web-atomic') {
                    throw new RuntimeException('web_atomic_publication');
                }
            }
        }
    }
    if ($mode === 'web') {
        $f = fopen($root.'/configuration.json', 'x+b');
        if ($f === false) {
            throw new RuntimeException('descriptor');
        }
        try {
            $bytes = json_encode($descriptors, JSON_THROW_ON_ERROR);
            if (fwrite($f, $bytes) !== strlen($bytes) || ! fflush($f) || ! fsync($f) || ! chmod($root.'/configuration.json', 0640)) {
                throw new RuntimeException('descriptor_write');
            }
        } finally {
            fclose($f);
        }
    }
    echo json_encode(['mode' => $mode, 'uid' => posix_geteuid(), 'gid' => posix_getegid(), 'groups' => posix_getgroups(),
        'disks' => ['documents', 'local', 'scientific_products'], 'actual_php_fpm_request' => false, 'transport' => 'none', 'linux_approved' => false], JSON_THROW_ON_ERROR)."\n";
} catch (Throwable $error) {
    $reason = $error instanceof RuntimeException && preg_match('/\A[a-z_]+\z/', $error->getMessage())
        ? $error->getMessage() : 'adapter_or_io_failure';
    // Fixed tokens only: no paths, environment or original adapter messages.
    fwrite(STDERR, 'storage_preflight_failed:'.$reason."; inspect only isolated synthetic paths\n");
    exit(1);
}
