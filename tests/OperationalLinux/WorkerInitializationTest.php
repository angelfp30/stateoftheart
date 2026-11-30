<?php

use App\Models\RunScientificProcessing;
use App\Services\Operations\SystemdWorkerBoundary;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use League\Flysystem\UnableToSetVisibility;
use Symfony\Component\Process\Process;
use Tests\Support\LinuxFileSearchProcess as Observer;
use Tests\TestCase;

require_once __DIR__.'/../Support/file_search_linux_fixtures.php';
require_once __DIR__.'/../Support/scientific_linux_fixtures.php';
require_once __DIR__.'/../Support/private_runtime_disks.php';

if (PHP_OS_FAMILY !== 'Linux') {
    test('initialization evidence needs real Ubuntu systemd')->skip('Windows does not certify this boundary.');

    return;
}
pest()->extend(TestCase::class)->use(DatabaseMigrations::class);
afterEach(function () {
    Date::setTestNow(null);
    Carbon::setTestNow(null);
});

test('initialization securely processes one innocent native job with fake HTTP', function (bool $science) {
    if ($science) {
        integratedConfigure();
        [$run, , $prefix, $descriptor] = scientificNativeFixture();
        $runId = $run->id;
    } else {
        linuxConfigureFixture();
        [$preparation, , $prefix, $descriptor] = linuxTrial();
        $runId = $preparation->run_id;
    }
    $worker = new Observer($descriptor, 'initialization', $prefix.'.initialization.events');
    try {
        $boot = $worker->awaitEvent('boot');
        $options = $worker->awaitEvent('options');
        $processing = $worker->awaitEvent('processing');
        $worker->awaitEvent('http', failOnJobException: true);
        $worker->awaitEvent('processed', failOnJobException: true);
        expect($worker->awaitEvent('exit')['code'])->toBe(0);
        expect(Observer::waitUntil(fn () => ! $worker->rootRunning() && $worker->liveMembers() === [], 10))->toBeTrue();
        expect(Observer::waitUntil(fn () => DB::selectOne('select count(*) as n from pg_stat_activity where pid = ?', [$processing['backend_pid']])->n === 0, 5))->toBeTrue();
        $connection = $science ? 'scientific_trial' : 'file_search_trial';
        $queue = ($science ? 'scientific-trial-' : 'file-search-trial-').$runId;
        expect($options['connection'])->toBe($connection)->and($options['queue'])->toBe($queue)
            ->and($options['timeout'])->toBe($science ? 150 : 90)->and($options['tries'])->toBe(1);
        expect($processing['connection'])->toBe($connection)->and($processing['queue'])->toBe($queue)
            ->and($processing['attempts'])->toBe(1);
        $snapshot = $options['unit'];
        SystemdWorkerBoundary::assertProperties($snapshot['all'], ['CapabilityBoundingSet' => '',
            'AmbientCapabilities' => '', 'NoNewPrivileges' => 'yes', 'MainPID' => (string) $boot['pid'],
            'InvocationID' => $boot['invocation_id']]);
        expect($snapshot['name'])->toBe($worker->unit)->and($snapshot['uid'])->not->toBe(0)
            ->and($snapshot['umask'])->toBe('0007');
        expect($snapshot['uid'])->toBe(posix_getpwnam('stateoftheart-worker')['uid'])
            ->not->toBe(posix_geteuid())->and($snapshot['gid'])->toBe(posix_getegid());
        expect($snapshot['authority_writable'])->toBeFalse()
            ->and($snapshot['authority_directory_writable'])->toBeFalse()
            ->and($snapshot['envelope_writable'])->toBeFalse()
            ->and($snapshot['journal_writable'])->toBeTrue();
        foreach ($snapshot['fixture_inputs'] as $name => $input) {
            expect($input['realpath'])->not->toBeFalse($name.' real path');
            expect($input['symlink'])->toBeFalse($name.' fixture input');
            expect($input['uid'])->toBe(posix_geteuid(), $name.' observer ownership');
            expect($input['gid'])->toBe(posix_getegid(), $name.' runtime group');
            expect($input['readable'])->toBeTrue($name.' worker read/traversal');
            expect($input['writable'])->toBe(! in_array($name, ['descriptor', 'envelope', 'signed_directory'], true), $name.' worker write');
            $expected = match ($name) {
                'descriptor', 'envelope' => 0640,
                'journal', 'marker' => 0660,
                'signed_directory' => 0750,
                default => 0770,
            };
            expect(octdec($input['mode']) & 0777)->toBe($expected, $name.' private mode');
        }
        foreach ($snapshot['code_paths'] as $path) {
            expect($path['realpath'])->not->toBeFalse();
            expect($path['writable'])->toBeFalse('Code or ancestor writable: '.$path['path']);
            expect($path['write_opened'])->toBeFalse('Effective code write: '.$path['path']);
        }
        foreach ($snapshot['runtime_locks'] as $name => $root) {
            expect($root['uid'])->toBe(posix_geteuid())->and($root['gid'])->toBe(posix_getegid());
            expect($root['mode'])->toBe('2770', $name.' shared lock directory');
            expect($root['writable'])->toBeTrue($name.' worker access');
            foreach ($root['files'] as $file) {
                expect($file['gid'])->toBe(posix_getegid());
                expect(octdec($file['mode']) & 0777)->toBe(0660);
                expect($file['writable'])->toBeTrue()->and($file['symlink'])->toBeFalse();
            }
        }
        expect($snapshot['all']['ProtectSystem'])->toBe('strict');
        expect($snapshot['all']['ControlGroup'])->toBe('/system.slice/'.$worker->unit);
        expect($snapshot['process_security']['NoNewPrivs'])->toBe('1');
        if ($snapshot['default_capability_present']) {
            expect($snapshot['default_capability_value'])->toBe('');
        } else {
            expect($snapshot['default_capability_value'])->toBeNull();
        }
        expect(array_filter($worker->events(), fn ($event) => $event['event'] === 'http'))->toHaveCount(1);
        if ($science) {
            expect(RunScientificProcessing::findOrFail($runId)->requests_reserved)->toBe(1);
        } else {
            expect($preparation->fresh()->remote_store_name)->not->toBeNull();
        }
        file_put_contents(storage_path('framework/testing/linux-operational/observations.jsonl'),
            json_encode(['scenario' => $science ? 'initialization:science' : 'initialization:document',
                'snapshot' => $snapshot, 'processing' => true, 'completed' => true,
                'transport' => 'http_fake', 'linux_approved' => false], JSON_THROW_ON_ERROR)."\n", FILE_APPEND | LOCK_EX);
    } finally {
        $worker->killAndConfirm();
    }
})->with([false, true]);

test('initialization private disks interoperate across distinct UIDs in the runtime group', function () {
    $previous = umask(0007);
    $root = null;
    $probeUnit = null;
    try {
        $root = privateRuntimeRoot();
        $nobody = posix_getpwnam('nobody');
        expect($nobody)->not->toBeFalse();
        expect($nobody['uid'])->not->toBe(posix_geteuid());
        $disks = [];
        foreach (['documents', 'local', 'scientific_products'] as $name) {
            $disk = privateRuntimeDisk($name, $root);
            $disk->put('web/probe', 'web');
            $disk->put('web/shared.lock', '');
            if ($name === 'scientific_products') {
                $disk->put('web/manifest.enc', 'web-initial');
            }
            $disks[$name] = $disk->getConfig();
        }
        $descriptor = $root.'/configuration.json';
        file_put_contents($descriptor, json_encode($disks, JSON_THROW_ON_ERROR));
        $probeUnit = 'stateoftheart-permissions-'.bin2hex(random_bytes(12)).'.service';
        $probe = new Process(['sudo', '-n', '/usr/bin/systemd-run', '--quiet',
            '--wait', '--pipe', '--collect', '--service-type=exec', '--unit='.$probeUnit,
            '--property=RuntimeMaxSec=15s', '--property=TimeoutStopSec=1s', '--property=KillMode=control-group',
            '--property=User=nobody', '--property=Group='.(string) posix_getegid(), '--property=UMask=0007',
            '--property=NoNewPrivileges=yes', '--property=CapabilityBoundingSet=', '--property=AmbientCapabilities=',
            '--property=ProtectSystem=strict', '--property=ReadWritePaths='.$root, '--setenv=APP_ENV=testing',
            PHP_BINARY, __DIR__.'/../Support/private_runtime_probe.php', $descriptor]);
        $probe->setTimeout(20);
        $probe->mustRun();
        $result = json_decode(trim($probe->getOutput()), true, 32, JSON_THROW_ON_ERROR);
        expect($result['uid'])->toBe($nobody['uid'])->and($result['gid'])->toBe(posix_getegid());
        foreach ($disks as $name => $config) {
            $disk = privateRuntimeDisk($name, $root);
            $evidence = $result['disks'][$name];
            expect($evidence['cross_read'])->toBeTrue()->and($evidence['own_write'])->toBeTrue();
            expect($evidence['foreign_put_supported'])->toBeFalse()
                ->and($evidence['partial_content_changed'])->toBeTrue()
                ->and($evidence['foreign_put_exception'])->toBe(UnableToSetVisibility::class)
                ->and($evidence['foreign_directory_chmod_exception'])->toBe(UnableToSetVisibility::class);
            expect($evidence['directory_reused_without_chmod'])->toBeTrue()
                ->and($evidence['lock_inode_preserved'])->toBeTrue()->and($evidence['exclusive_created'])->toBeTrue();
            expect($disk->get('web/probe'))->toBe('partial-write-before-chmod');
            expect($disk->get('worker/probe'))->toBe('worker-own-rewrite');
            expect($disk->get('web/exclusive'))->toBe('immutable-synthetic');
            // Repair only the synthetic negative probe as its original owner, never treat it as success.
            expect($disk->put('web/probe', 'web-restored'))->toBeTrue();
            if ($name === 'scientific_products') {
                expect(str_starts_with($disk->get('worker/runtime.docx'), 'PK'))->toBeTrue();
                expect(fileperms($disk->path('worker/runtime.docx')) & 0777)->toBe(0660);
                expect(filegroup($disk->path('worker/runtime.docx')))->toBe(posix_getegid());
                expect($disk->get('web/manifest.enc'))->toBe('worker-atomic');
                expect($evidence['atomic']['uid'])->toBe($nobody['uid'])->and($evidence['atomic']['mode'])->toBe('0660');
                expect($disk->put('web/manifest.pending', 'web-atomic'))->toBeTrue();
                expect($disk->move('web/manifest.pending', 'web/manifest.enc'))->toBeTrue();
                expect($disk->get('web/manifest.enc'))->toBe('web-atomic');
            }
            clearstatcache();
            expect(fileperms($disk->path('worker/probe')) & 0777)->toBe(0660, $name.' worker file');
            expect(filegroup($disk->path('worker/probe')))->toBe(posix_getegid());
            expect(fileperms($disk->path('worker')) & 0777)->toBe(0770, $name.' worker directory');
            expect(fileperms($disk->path('worker')) & 02000)->toBe(02000);
        }
        file_put_contents(storage_path('framework/testing/linux-operational/observations.jsonl'),
            json_encode(['scenario' => 'initialization:runtime-group', 'distinct_uids' => true,
                'group' => posix_getegid(), 'umask' => '0007', 'disks' => array_keys($disks),
                'operations' => $result['disks'], 'actual_php_fpm' => false, 'linux_approved' => false], JSON_THROW_ON_ERROR)."\n", FILE_APPEND | LOCK_EX);
    } finally {
        umask($previous);
        if ($probeUnit !== null) {
            $stop = new Process(['sudo', '-n', '/usr/bin/systemctl', 'stop', $probeUnit]);
            $stop->setTimeout(5);
            $stop->run();
        }
        if ($root !== null) {
            privateRuntimeCleanup($root);
        }
    }
});

test('initialization rejects effectively writable code using the production guard', function () {
    linuxConfigureFixture();
    [, , $prefix, $descriptor] = linuxTrial();
    $root = privateRuntimeRoot();
    file_put_contents($root.'/artisan', 'data-only writable sentinel');
    if (! chmod($root.'/artisan', 0660)) {
        throw new RuntimeException('Cannot prepare writable code sentinel.');
    }
    foreach (['app', 'bootstrap', 'config', 'vendor', 'ops'] as $path) {
        if (! mkdir($root.'/'.$path, 0770) || ! chmod($root.'/'.$path, 02770)) {
            throw new RuntimeException('Cannot prepare writable code directory.');
        }
    }
    $fixture = json_decode(file_get_contents($descriptor), true, 32, JSON_THROW_ON_ERROR);
    $fixture['mutable_code_root'] = $root;
    file_put_contents($descriptor, json_encode($fixture, JSON_THROW_ON_ERROR));
    $worker = new Observer($descriptor, 'mutable-code', $prefix.'.mutable.events');
    try {
        $error = $worker->awaitEvent('fixture_error');
        expect($error['type'])->toBe('worker_boundary_mutable_code');
        expect($error['uid'])->toBe(posix_getpwnam('stateoftheart-worker')['uid']);
        $artisan = array_values(array_filter($error['code_paths'], fn ($path) => $path['path'] === $root.'/artisan'));
        expect($artisan)->toHaveCount(1);
        expect($artisan[0]['writable'])->toBeTrue()->and($artisan[0]['write_opened'])->toBeTrue();
        expect($worker->event('options'))->not->toBeNull();
        expect($worker->event('processing'))->toBeNull()->and($worker->event('http'))->toBeNull();
        expect(DB::table('jobs')->whereNotNull('reserved_at')->count())->toBe(0);
    } finally {
        $worker->killAndConfirm();
        privateRuntimeCleanup($root);
    }
});

test('isolated EC2 storage scripts complete web worker verify and reject reuse', function () {
    $previous = umask(0007);
    $root = privateRuntimeRoot();
    $unit = 'stateoftheart-storage-preflight-'.bin2hex(random_bytes(12)).'.service';
    try {
        $web = new Process([PHP_BINARY, dirname(__DIR__, 2).'/ops/preflight-storage.php', 'web', $root],
            null, ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'must_not_connect', 'GEMINI_API_KEY' => '']);
        $web->setTimeout(15)->mustRun();
        expect(json_decode($web->getOutput(), true)['mode'])->toBe('web');
        $used = new Process([PHP_BINARY, dirname(__DIR__, 2).'/ops/preflight-storage.php', 'web', $root],
            null, ['APP_ENV' => 'testing']);
        $used->setTimeout(15)->run();
        expect($used->getExitCode())->toBe(1)->and($used->getErrorOutput())->toContain('synthetic_output_exists');
        $probe = new Process(['sudo', '-n', '/usr/bin/systemd-run', '--quiet', '--wait', '--pipe', '--collect',
            '--service-type=exec', '--unit='.$unit, '--property=RuntimeMaxSec=15s', '--property=TimeoutStopSec=1s',
            '--property=KillMode=control-group', '--property=User=nobody', '--property=Group='.(string) posix_getegid(),
            '--property=UMask=0007', '--property=NoNewPrivileges=yes', '--property=CapabilityBoundingSet=',
            '--property=AmbientCapabilities=', '--property=ProtectSystem=strict', '--property=ReadWritePaths='.$root,
            '--property=ReadOnlyPaths='.$root.'/configuration.json', '--setenv=APP_ENV=testing',
            PHP_BINARY, dirname(__DIR__).'/Support/private_runtime_probe.php', $root.'/configuration.json']);
        $probe->setTimeout(20)->mustRun();
        $result = json_decode($probe->getOutput(), true, 32, JSON_THROW_ON_ERROR);
        expect($result['uid'])->toBe(posix_getpwnam('nobody')['uid']);
        expect(array_keys($result['disks']))->toBe(['documents', 'local', 'scientific_products']);
        foreach ($result['disks'] as $operations) {
            expect($operations['cross_read'])->toBeTrue()->and($operations['own_write'])->toBeTrue()
                ->and($operations['foreign_put_supported'])->toBeFalse()->and($operations['partial_content_changed'])->toBeTrue()
                ->and($operations['lock_inode_preserved'])->toBeTrue()->and($operations['exclusive_created'])->toBeTrue();
        }
        $verify = new Process([PHP_BINARY, dirname(__DIR__, 2).'/ops/preflight-storage.php', 'verify', $root],
            null, ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'must_not_connect', 'GEMINI_API_KEY' => '']);
        $verify->setTimeout(15)->mustRun();
        expect(json_decode($verify->getOutput(), true)['mode'])->toBe('verify');
        foreach (['documents', 'local', 'scientific_products'] as $name) {
            expect(file_get_contents($root.'/'.$name.'/web/probe'))->toBe('web-restored');
        }
        expect(file_get_contents($root.'/scientific_products/web/manifest.enc'))->toBe('web-atomic');
    } finally {
        $stop = new Process(['sudo', '-n', '/usr/bin/systemctl', 'stop', $unit]);
        $stop->setTimeout(5)->run();
        umask($previous);
        privateRuntimeCleanup($root);
    }
});
