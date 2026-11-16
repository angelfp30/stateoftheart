<?php

use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Process;

beforeEach(function () {
    $this->patchDirectory = sys_get_temp_dir().'/pdfparser-patch-'.bin2hex(random_bytes(8));
    $this->vendorDirectory = $this->patchDirectory.'/vendor';
    mkdir($this->vendorDirectory.'/smalot/pdfparser/src/Smalot/PdfParser', 0700, true);
    mkdir($this->vendorDirectory.'/composer', 0700, true);
    $this->target = $this->vendorDirectory.'/smalot/pdfparser/src/Smalot/PdfParser/Font.php';
    $root = dirname(__DIR__, 2);
    $this->manifest = json_decode(file_get_contents($root.'/patches/pdfparser/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
    $this->patched = file_get_contents($root.'/vendor/'.$this->manifest['target']);
    // Recover the exact preimage from the reviewed diff and installed postimage.
    // Both checksums must match the independently pinned manifest.
    $before = [];
    $after = [];
    foreach (array_slice(explode("\n", rtrim(file_get_contents($root.'/patches/pdfparser/2.13.1-bfrange.patch'), "\n")), 3) as $line) {
        if ($line[0] === ' ' || $line[0] === '-') {
            $before[] = substr($line, 1);
        }
        if ($line[0] === ' ' || $line[0] === '+') {
            $after[] = substr($line, 1);
        }
    }
    $this->original = str_replace(implode("\n", $after), implode("\n", $before), $this->patched);
    expect(hash('sha256', $this->patched))->toBe($this->manifest['patched_sha256'])
        ->and(hash('sha256', $this->original))->toBe($this->manifest['original_sha256']);
    file_put_contents($this->target, $this->original);
    file_put_contents($this->vendorDirectory.'/composer/installed.json', json_encode([
        'packages' => [['name' => 'smalot/pdfparser', 'version' => 'v2.13.1']],
    ], JSON_THROW_ON_ERROR));
    $this->applyPatch = fn () => (new Process([
        PHP_BINARY, $root.'/tools/apply_pdfparser_patch.php', '--vendor-dir='.$this->vendorDirectory,
    ], $root))->mustRun();
});

afterEach(function () {
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($this->patchDirectory, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($iterator as $entry) {
        $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($this->patchDirectory);
});

test('the reviewed patch applies from pristine dependency bytes and is idempotent', function () {
    $first = ($this->applyPatch)();
    expect(file_get_contents($this->target))->toBe($this->patched)
        ->and($first->getOutput())->toContain('Applied');
    $second = ($this->applyPatch)();
    expect(file_get_contents($this->target))->toBe($this->patched)
        ->and($second->getOutput())->toContain('already applied')
        ->and(glob($this->target.'.patch-*'))->toBe([]);
});

test('unrecognized dependency content is left untouched', function () {
    $unknown = $this->original."\n// unexpected change\n";
    file_put_contents($this->target, $unknown);
    expect($this->applyPatch)->toThrow(ProcessFailedException::class);
    expect(file_get_contents($this->target))->toBe($unknown);
});

test('a different or missing package version is rejected before writing', function (array $packages) {
    file_put_contents($this->vendorDirectory.'/composer/installed.json', json_encode(['packages' => $packages], JSON_THROW_ON_ERROR));
    expect($this->applyPatch)->toThrow(ProcessFailedException::class);
    expect(file_get_contents($this->target))->toBe($this->original);
})->with([
    'different version' => [[['name' => 'smalot/pdfparser', 'version' => 'v2.14.0']]],
    'not installed' => [[]],
]);
