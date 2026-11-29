<?php

use Illuminate\Container\Container;
use Illuminate\Filesystem\FilesystemManager;

// Disposable Linux CI only: no Laravel kernel, dotenv, database or provider.
require dirname(__DIR__, 2).'/vendor/autoload.php';
if (PHP_OS_FAMILY !== 'Linux' || getenv('APP_ENV') !== 'testing' || posix_geteuid() === 0) {
    throw new RuntimeException('Isolated unprivileged Linux probe required.');
}
$descriptor = realpath($argv[1]);
$prefix = realpath(dirname(__DIR__, 2).'/storage/framework/testing').'/private-runtime-';
if ($descriptor === false || ! str_starts_with($descriptor, $prefix)) {
    throw new RuntimeException('Invalid disposable descriptor.');
}
$configurations = json_decode(file_get_contents($descriptor), true, 32, JSON_THROW_ON_ERROR);
$manager = new FilesystemManager(new Container);
foreach ($configurations as $name => $config) {
    if (! in_array($name, ['documents', 'local', 'scientific_products'], true)
        || ! str_starts_with(realpath($config['root']), dirname($descriptor).'/')) {
        throw new RuntimeException('Invalid disposable disk.');
    }
    $disk = $manager->createLocalDriver($config, $name);
    if ($disk->get('web/probe') !== 'web' || ! $disk->put('web/probe', 'web-worker')
        || ! $disk->put('worker/probe', 'worker')) {
        throw new RuntimeException('Runtime group interoperability failed.');
    }
}
echo json_encode(['uid' => posix_geteuid(), 'gid' => posix_getegid()], JSON_THROW_ON_ERROR)."\n";
