<?php

use Symfony\Component\Process\Process;
use Tests\TestCase;

require_once __DIR__.'/../Support/private_runtime_disks.php';
pest()->extend(TestCase::class);

test('locked local adapters create fresh roots before any write', function () {
    $root = privateRuntimeRoot();
    try {
        foreach (['documents', 'local', 'scientific_products'] as $name) {
            expect(is_dir($root.'/'.$name))->toBeFalse();
            $disk = privateRuntimeDisk($name, $root);
            expect(is_dir($root.'/'.$name))->toBeTrue()
                ->and($disk->allFiles())->toBe([]);
        }
    } finally {
        privateRuntimeCleanup($root);
    }
});

test('storage probe dependencies work offline without development services or application bootstrap', function () {
    $root = privateRuntimeRoot();
    try {
        file_put_contents($root.'/dependencies.php', <<<'PHP'
<?php
require $argv[1].'/vendor/autoload.php';
foreach (['laravel/framework', 'league/flysystem', 'league/flysystem-local', 'phpoffice/phpword', 'phpoffice/math'] as $package) {
    if (! \Composer\InstalledVersions::isInstalled($package, false)) {
        exit(10);
    }
}
$app = new \Illuminate\Foundation\Application($argv[1]);
$manager = new \Illuminate\Filesystem\FilesystemManager($app);
$configuration = require $argv[1].'/config/filesystems.php';
foreach (['documents', 'local', 'scientific_products'] as $name) {
    $config = [...$configuration['disks'][$name], 'root' => $argv[2].'/'.$name];
    $disk = $manager->createLocalDriver($config, $name);
    if (! $disk->put('probe', 'synthetic') || $disk->get('probe') !== 'synthetic') {
        exit(11);
    }
}
$data = ['topic' => 'Synthetic', 'notice' => 'Synthetic', 'availability' => 'partial',
    'writing' => ['writing_blocks' => [['content' => 'Synthetic', 'block_type' => 'paragraph']]], 'references' => []];
(new \App\Services\Products\ScientificProductRenderer)->docx($data, $argv[2].'/synthetic.docx');
if (! str_starts_with(file_get_contents($argv[2].'/synthetic.docx'), 'PK') || $app->hasBeenBootstrapped()
    || $app->bound('db') || $app->bound('http') || class_exists(\Dotenv\Dotenv::class, false)
    || in_array($argv[1].'/bootstrap/app.php', get_included_files(), true)) {
    exit(12);
}
echo "production_dependencies_offline\n";
PHP);
        $process = new Process([PHP_BINARY, $root.'/dependencies.php', dirname(__DIR__, 2), $root], null,
            ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'must_not_connect', 'GEMINI_API_KEY' => '']);
        $process->setTimeout(15)->run();
        expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
            ->and(trim($process->getOutput()))->toBe('production_dependencies_offline');
    } finally {
        privateRuntimeCleanup($root);
    }
});

function storagePreflightProcess(string $mode, string $root): Process
{
    $process = new Process([PHP_BINARY, dirname(__DIR__, 2).'/ops/preflight-storage.php', $mode, $root],
        null, ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'must_not_connect', 'GEMINI_API_KEY' => '']);
    $process->setTimeout(15);
    $process->run();

    return $process;
}

if (PHP_OS_FAMILY !== 'Linux') {
    test('storage entrypoint refuses non Linux before creating outputs', function () {
        $root = privateRuntimeRoot();
        try {
            $process = storagePreflightProcess('web', $root);
            expect($process->getExitCode())->toBe(1)
                ->and($process->getErrorOutput())->toContain('isolated_unprivileged_linux_testing_required')
                ->and(array_diff(scandir($root), ['.', '..']))->toBe([]);
        } finally {
            privateRuntimeCleanup($root);
        }
    });

    return;
}

test('real web preflight accepts a new root and rejects reuse without changing evidence', function () {
    $previous = umask(0007);
    $root = privateRuntimeRoot();
    try {
        $process = storagePreflightProcess('web', $root);
        expect($process->getExitCode())->toBe(0, $process->getErrorOutput());
        $descriptors = json_decode(file_get_contents($root.'/configuration.json'), true, 32, JSON_THROW_ON_ERROR);
        expect(array_keys($descriptors))->toBe(['documents', 'local', 'scientific_products']);
        $before = [];
        foreach ($descriptors as $name => $config) {
            expect($config['root'])->toBe($root.'/'.$name);
            $path = $root.'/'.$name.'/web/probe';
            expect(file_get_contents($path))->toBe('web')
                ->and(fileperms($path) & 0777)->toBe(0660)
                ->and(fileperms(dirname($path)) & 02777)->toBe(02770);
            $before[$path] = [fileinode($path), hash_file('sha256', $path)];
        }
        $hash = hash_file('sha256', $root.'/configuration.json');
        $process = storagePreflightProcess('web', $root);
        expect($process->getExitCode())->toBe(1)->and($process->getErrorOutput())->toContain('synthetic_output_exists');
        foreach ($before as $path => $identity) {
            expect([fileinode($path), hash_file('sha256', $path)])->toBe($identity);
        }
        expect(hash_file('sha256', $root.'/configuration.json'))->toBe($hash);
        // An incomplete descriptor must fail before any worker write, not pass with fewer disks.
        file_put_contents($root.'/configuration.json', '{}');
        $worker = new Process([PHP_BINARY, dirname(__DIR__).'/Support/private_runtime_probe.php', $root.'/configuration.json'],
            null, ['APP_ENV' => 'testing']);
        $worker->setTimeout(15)->run();
        expect($worker->getExitCode())->not->toBe(0);
        expect($worker->getErrorOutput())->toContain('Incomplete disposable disks.');
        foreach (array_keys($descriptors) as $name) {
            expect(is_dir($root.'/'.$name.'/worker'))->toBeFalse();
        }
    } finally {
        umask($previous);
        privateRuntimeCleanup($root);
    }
});

test('web checks every existing output before initializing any adapter', function (string $existing) {
    $root = privateRuntimeRoot();
    try {
        if ($existing === 'configuration.json') {
            file_put_contents($root.'/'.$existing, 'synthetic existing descriptor');
        } else {
            mkdir($root.'/'.$existing, 0770);
        }
        $process = storagePreflightProcess('web', $root);
        expect($process->getExitCode())->toBe(1)->and($process->getErrorOutput())->toContain('synthetic_output_exists');
        foreach (['documents', 'local', 'scientific_products'] as $name) {
            expect(is_dir($root.'/'.$name))->toBe($name === $existing);
        }
        if ($existing === 'configuration.json') {
            expect(file_get_contents($root.'/'.$existing))->toBe('synthetic existing descriptor');
        }
    } finally {
        privateRuntimeCleanup($root);
    }
})->with(['documents', 'scientific_products', 'configuration.json']);

test('verify rejects absent inputs without creating adapter roots', function () {
    $root = privateRuntimeRoot();
    try {
        $process = storagePreflightProcess('verify', $root);
        expect($process->getExitCode())->toBe(1)->and($process->getErrorOutput())->toContain('synthetic_input_missing_or_unsafe')
            ->and(array_diff(scandir($root), ['.', '..']))->toBe([]);
    } finally {
        privateRuntimeCleanup($root);
    }
});
