<?php

use App\Services\Products\ScientificProductRenderer;
use App\Support\PrivateRuntimeDirectory;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Foundation\Application;
use League\Flysystem\UnableToSetVisibility;

// Disposable Linux CI / EC2 preflight only: no kernel/dotenv bootstrap, database or HTTP.
require dirname(__DIR__, 2).'/vendor/autoload.php';
if (PHP_OS_FAMILY !== 'Linux' || getenv('APP_ENV') !== 'testing' || posix_geteuid() === 0) {
    throw new RuntimeException('Isolated unprivileged Linux probe required.');
}
$descriptorPath = $argv[1] ?? '';
$descriptor = realpath($descriptorPath);
$parent = realpath(dirname(__DIR__, 2).'/storage/framework/testing');
$prefix = $parent.'/private-runtime-';
$root = $descriptor === false ? '' : dirname($descriptor);
if ($parent === false || $descriptor === false || is_link($descriptorPath)
    || basename($descriptor) !== 'configuration.json' || ! str_starts_with($root, $prefix)
    || ! preg_match('/\A[a-f0-9]{24}\z/', substr($root, strlen($prefix)))) {
    throw new RuntimeException('Invalid disposable descriptor.');
}
$bytes = file_get_contents($descriptor);
if ($bytes === false) {
    throw new RuntimeException('Unreadable disposable descriptor.');
}
$configurations = json_decode($bytes, true, 32, JSON_THROW_ON_ERROR);
$names = ['documents', 'local', 'scientific_products'];
if (! is_array($configurations) || array_keys($configurations) !== $names) {
    throw new RuntimeException('Incomplete disposable disks.');
}
// Validate the complete descriptor before creating an adapter or writing a probe.
foreach ($configurations as $name => $config) {
    $expected = $root.'/'.$name;
    if (! is_array($config) || ($config['driver'] ?? null) !== 'local' || ($config['root'] ?? null) !== $expected
        || ! is_dir($expected) || is_link($expected) || realpath($expected) !== $expected) {
        throw new RuntimeException('Invalid disposable disk.');
    }
    $required = ['web', 'web/probe', 'web/shared.lock'];
    if ($name === 'scientific_products') {
        $required[] = 'web/manifest.enc';
    }
    foreach ($required as $relative) {
        $path = $expected.'/'.$relative;
        if (is_link($path) || realpath($path) !== $path
            || ($relative === 'web' ? ! is_dir($path) : ! is_file($path))) {
            throw new RuntimeException('Missing or unsafe disposable input.');
        }
    }
    foreach ([$expected.'/worker', $expected.'/web/exclusive'] as $output) {
        if (file_exists($output) || is_link($output)) {
            throw new RuntimeException('Disposable worker output exists.');
        }
    }
}
$manager = new FilesystemManager(new Application(dirname(__DIR__, 2))); // Paths only; no kernel/dotenv bootstrap or DB.
$results = [];
foreach ($configurations as $name => $config) {
    // Surface adapter failures even for local, whose normal Laravel wrapper returns false.
    $config['throw'] = true;
    $disk = $manager->createLocalDriver($config, $name);
    if ($disk->get('web/probe') !== 'web' || ! $disk->put('worker/probe', 'worker')
        || ! $disk->put('worker/probe', 'worker-own-rewrite')) {
        throw new RuntimeException('Runtime own-write or cross-read failed.');
    }
    PrivateRuntimeDirectory::ensure($disk, 'web');
    try {
        $disk->makeDirectory('web');
        throw new RuntimeException('Foreign directory chmod unexpectedly succeeded.');
    } catch (UnableToSetVisibility $error) {
        $directoryDenied = $error::class;
    }
    $originalOwner = fileowner($disk->path('web/probe'));
    $originalInode = fileinode($disk->path('web/probe'));
    try {
        $disk->put('web/probe', 'partial-write-before-chmod');
        throw new RuntimeException('Foreign in-place put unexpectedly succeeded.');
    } catch (UnableToSetVisibility $error) {
        $fileDenied = $error::class;
    }
    clearstatcache();
    if ($disk->get('web/probe') !== 'partial-write-before-chmod'
        || fileowner($disk->path('web/probe')) !== $originalOwner
        || fileinode($disk->path('web/probe')) !== $originalInode
        || (fileperms($disk->path('web/probe')) & 0777) !== 0660) {
        throw new RuntimeException('Foreign partial-write evidence missing.');
    }
    $lockPath = $disk->path('web/shared.lock');
    $inode = fileinode($lockPath);
    $lock = fopen($lockPath, 'c+b');
    if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
        throw new RuntimeException('Shared lock unavailable.');
    }
    flock($lock, LOCK_UN);
    fclose($lock);
    clearstatcache(true, $lockPath);
    if (fileinode($lockPath) !== $inode) {
        throw new RuntimeException('Shared lock inode changed.');
    }
    $exclusive = fopen($disk->path('web/exclusive'), 'x+b');
    if ($exclusive === false || fwrite($exclusive, 'immutable-synthetic') !== 19
        || ! fflush($exclusive) || ! fsync($exclusive)) {
        throw new RuntimeException('Exclusive publication failed.');
    }
    fclose($exclusive);
    $atomic = null;
    if ($name === 'scientific_products') {
        if (! $disk->put('worker/manifest.pending', 'worker-atomic')
            || ! $disk->move('worker/manifest.pending', 'web/manifest.enc')) {
            throw new RuntimeException('Private atomic publication failed.');
        }
        clearstatcache();
        $data = ['topic' => 'Synthetic', 'notice' => 'Synthetic', 'availability' => 'partial',
            'writing' => ['writing_blocks' => [['content' => 'Synthetic', 'block_type' => 'paragraph']]],
            'references' => []];
        (new ScientificProductRenderer)->docx($data, $disk->path('worker/runtime.docx'));
        if (! $disk->setVisibility('worker/runtime.docx', 'private')) {
            throw new RuntimeException('New private DOCX visibility failed.');
        }
        $atomic = ['uid' => fileowner($disk->path('web/manifest.enc')),
            'mode' => sprintf('%04o', fileperms($disk->path('web/manifest.enc')) & 0777)];
    }
    $results[$name] = ['cross_read' => true, 'own_write' => true,
        'foreign_put_supported' => false, 'foreign_put_exception' => $fileDenied,
        'partial_content_changed' => true, 'original_owner' => $originalOwner,
        'foreign_directory_chmod_exception' => $directoryDenied,
        'directory_reused_without_chmod' => true, 'lock_inode_preserved' => true,
        'exclusive_created' => true, 'atomic' => $atomic];
}
echo json_encode(['uid' => posix_geteuid(), 'gid' => posix_getegid(), 'disks' => $results], JSON_THROW_ON_ERROR)."\n";
