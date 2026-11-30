<?php

use App\Services\Documents\BoundedPdfProcess;
use App\Services\Documents\PdfInspector;
use Symfony\Component\Process\Process;
use Tests\Support\PdfFixtureFactory;

function popplerLiveGroup(int $group): array
{
    $members = [];
    foreach (glob('/proc/[0-9]*/stat') as $path) {
        $stat = @file_get_contents($path);
        if ($stat === false) {
            continue;
        }
        $fields = explode(' ', substr($stat, strrpos($stat, ')') + 2));
        if ((int) $fields[2] === $group && ! in_array($fields[0], ['Z', 'X'], true)) {
            $members[] = $path;
        }
    }

    return $members;
}

// Disposable Ubuntu full CI only; missing packages or restrictions are failures, not skips.
test('installed genuine Poppler handles generated filter and UTF16 compatibility without changing originals', function (string $kind) {
    expect(PHP_OS_FAMILY)->toBe('Linux');
    $path = tempnam(sys_get_temp_dir(), 'sota-native-pdf-');
    $bytes = PdfFixtureFactory::compatibility($kind);
    file_put_contents($path, $bytes);
    try {
        $result = (new PdfInspector)->inspect($path, 10485760, 16777216, 128, withText: true);
        expect($result['fallback_reason'] ?? null)->toBeNull();
        expect($result['structure'])->toBe('valid_by_local_parser')
            ->and($result['text_diagnostic'])->toBe('recovered')
            ->and($result['parser_version'])->toMatch('/\As2\.13\.1\+p[0-9]+\.[0-9]+\.[0-9]+\z/')
            ->and($result['_pages'])->toHaveCount(1)
            ->and(file_get_contents($path))->toBe($bytes);
        if ($kind === 'unicode-pair' || $kind === 'actual-text') {
            expect(implode('', $result['_pages']))->toContain("\xf0\x9d\x91\x91");
        }
        $directory = dirname(__DIR__, 2).'/storage/framework/testing/linux-operational';
        if (! is_dir($directory)) {
            expect(mkdir($directory, 0700, true))->toBeTrue();
        }
        $evidence = ['scenario' => 'poppler-native-compatibility', 'fixture' => $kind,
            'parser_version' => $result['parser_version'], 'pages' => $result['pages'],
            'replacements' => $result['replacement_characters'] ?? 0, 'transport' => 'none', 'linux_approved' => false];
        expect(file_put_contents($directory.'/observations.jsonl', json_encode($evidence, JSON_THROW_ON_ERROR)."\n", FILE_APPEND | LOCK_EX))->toBeGreaterThan(0);
    } finally {
        unlink($path);
    }
})->with(['ascii85', 'unicode-pair', 'actual-text']);

test('native limits prevent descendants and preserve a bounded address space without sudo', function () {
    $php = realpath(PHP_BINARY);
    expect($php)->toStartWith('/usr/bin/');
    $runner = new BoundedPdfProcess;
    $code = '$limits=file_get_contents("/proc/self/limits"); $p=@proc_open(["/usr/bin/sleep","1"],[0=>["pipe","r"],1=>["pipe","w"],2=>["pipe","w"]],$pipes); if($p!==false){proc_terminate($p,9);proc_close($p);exit(91);} echo $limits;';
    $output = $runner->run($php, ['-n', '-r', $code], hrtime(true) / 1e9 + 3, 8192);
    expect($output['stderr'])->toBe('')
        ->and($output['stdout'])->toMatch('/Max address space\s+134217728\s+134217728/')
        ->and($output['stdout'])->toMatch('/Max processes\s+1\s+1/')
        ->and($output['stdout'])->toMatch('/Max core file size\s+0\s+0/');
});

test('native deadline kills the utility group and no live process survives', function () {
    $marker = tempnam(sys_get_temp_dir(), 'sota-native-pid-');
    try {
        $code = '$s=file_get_contents("/proc/self/stat"); $f=explode(" ",substr($s,strrpos($s,")")+2)); file_put_contents($argv[1],json_encode([getmypid(),(int)$f[2]])); while(true){usleep(1000);}';
        $start = hrtime(true) / 1e9;
        expect(fn () => (new BoundedPdfProcess)->run(realpath(PHP_BINARY), ['-n', '-r', $code, $marker], $start + 2, 4096))
            ->toThrow(RuntimeException::class);
        expect(hrtime(true) / 1e9 - $start)->toBeGreaterThanOrEqual(1.8)->toBeLessThan(3);
        [$pid, $group] = json_decode(file_get_contents($marker), true, 8, JSON_THROW_ON_ERROR);
        // Test observation only: no kill or cleanup signal can make this assertion pass.
        $until = hrtime(true) / 1e9 + 0.5;
        while (popplerLiveGroup($group) !== [] && hrtime(true) / 1e9 < $until) {
            usleep(1000);
        }
        expect(popplerLiveGroup($group))->toBe([])->and($pid)->toBeGreaterThan(0);
    } finally {
        unlink($marker);
    }
});

test('native memory and output limits reject rather than publishing partial success', function (string $kind) {
    $code = $kind === 'memory' ? 'ini_set("memory_limit","-1"); echo str_repeat("x",268435456);'
        : 'while(true){echo str_repeat("x",8192);}';
    expect(fn () => (new BoundedPdfProcess)->run(realpath(PHP_BINARY), ['-n', '-r', $code], hrtime(true) / 1e9 + 3, 1024))
        ->toThrow(RuntimeException::class, $kind === 'output' ? 'poppler_output_limit' : 'poppler_process_failed');
})->with(['memory', 'output']);

test('native fallback rejects missing or untrusted executable paths', function (string $path) {
    expect(fn () => (new BoundedPdfProcess)->run($path, [], hrtime(true) / 1e9 + 1, 1024))
        ->toThrow(RuntimeException::class, 'poppler_binary_unavailable');
})->with(['/tmp/not-a-trusted-pdf-binary', '/usr/bin/stateoftheart-missing-pdf-binary']);

test('independent native deadline still terminates its group after the calling PHP is killed', function () {
    $marker = tempnam(sys_get_temp_dir(), 'sota-orphan-pid-');
    $autoload = dirname(__DIR__, 2).'/vendor/autoload.php';
    $child = '$s=file_get_contents("/proc/self/stat"); $f=explode(" ",substr($s,strrpos($s,")")+2));file_put_contents($argv[1],$f[2]); while(true){usleep(1000);}';
    $code = 'require $argv[1]; (new App\\Services\\Documents\\BoundedPdfProcess)->run($argv[2],["-n","-r",$argv[3],$argv[4]],hrtime(true)/1e9+2,4096);';
    $parent = new Process([PHP_BINARY, '-r', $code, $autoload, realpath(PHP_BINARY), $child, $marker]);
    $parent->start();
    $group = null;
    try {
        $until = hrtime(true) / 1e9 + 1;
        while (filesize($marker) === 0 && hrtime(true) / 1e9 < $until) {
            clearstatcache(true, $marker);
            usleep(1000);
        }
        $group = (int) file_get_contents($marker);
        expect($group)->toBeGreaterThan(0);
        expect(posix_kill($parent->getPid(), 9))->toBeTrue(); // Only the calling PHP, not timeout/native group.
        $until = hrtime(true) / 1e9 + 3;
        while (popplerLiveGroup($group) !== [] && hrtime(true) / 1e9 < $until) {
            usleep(1000);
        }
        expect(popplerLiveGroup($group))->toBe([]);
    } finally {
        // Cleanup only after assertions; its signal is not credited as timeout proof.
        if ($group !== null && $group > 0) {
            @posix_kill(-$group, 9);
        }
        $parent->stop(0, 9);
        unlink($marker);
    }
});
