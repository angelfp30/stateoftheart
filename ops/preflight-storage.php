<?php

use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Foundation\Application;

require dirname(__DIR__).'/vendor/autoload.php';
try {
    if (PHP_OS_FAMILY !== 'Linux' || getenv('APP_ENV') !== 'testing' || posix_geteuid() === 0) {
        throw new RuntimeException('isolated_unprivileged_linux_testing_required');
    }
    $app = new Application(dirname(__DIR__)); // Paths only; no kernel, dotenv, providers or DB.
    $mode = $argv[1] ?? '';
    $root = realpath($argv[2] ?? '');
    $prefix = realpath($app->storagePath('framework/testing')).'/private-runtime-';
    if ($root === false || ! str_starts_with($root, $prefix) || ! preg_match('/\A[a-f0-9]{24}\z/', substr($root, strlen($prefix)))
        || ! in_array($mode, ['web', 'verify'], true)) {
        throw new RuntimeException('isolated_path_or_mode');
    }
    $configuration = require dirname(__DIR__).'/config/filesystems.php';
    $manager = new FilesystemManager($app);
    $descriptors = [];
    foreach (['documents', 'local', 'scientific_products'] as $name) {
        $config = [...$configuration['disks'][$name], 'root' => $root.'/'.$name, 'throw' => true];
        $disk = $manager->createLocalDriver($config, $name);
        if ($mode === 'web') {
            if (is_dir($root.'/'.$name)) {
                throw new RuntimeException('synthetic_output_exists');
            }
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
                if ($disk->get('web/manifest.enc') !== 'worker-atomic' || ! str_starts_with($disk->get('worker/runtime.docx'), 'PK')) {
                    throw new RuntimeException('worker_private_products');
                }
                $disk->put('web/manifest.pending', 'web-atomic');
                $disk->move('web/manifest.pending', 'web/manifest.enc');
                if ($disk->get('web/manifest.enc') !== 'web-atomic') {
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
} catch (Throwable) {
    fwrite(STDERR, "storage_preflight_failed; inspect only isolated synthetic paths\n");
    exit(1);
}
