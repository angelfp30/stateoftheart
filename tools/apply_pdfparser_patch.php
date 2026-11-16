<?php

/**
 * Apply the reviewed, single-file pdfparser patch without a Composer plugin.
 * No framework bootstrap, environment credentials, shell patch tool or network.
 */
$root = dirname(__DIR__);
$vendor = $root.'/vendor';
if (count($argv) === 2 && str_starts_with($argv[1], '--vendor-dir=')) {
    $vendor = substr($argv[1], strlen('--vendor-dir='));
} elseif (count($argv) !== 1) {
    fwrite(STDERR, "Usage: php tools/apply_pdfparser_patch.php [--vendor-dir=PATH]\n");
    exit(1);
}

try {
    $manifest = json_decode(file_get_contents($root.'/patches/pdfparser/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
    $installed = json_decode(file_get_contents($vendor.'/composer/installed.json'), true, 512, JSON_THROW_ON_ERROR);
    $package = null;
    foreach ($installed['packages'] ?? $installed as $candidate) {
        if (($candidate['name'] ?? null) === 'smalot/pdfparser') {
            $package = $candidate;
            break;
        }
    }
    if ($package === null || ltrim($package['version'], 'v') !== $manifest['version']) {
        throw new RuntimeException('Expected exactly smalot/pdfparser '.$manifest['version'].'.');
    }
    $target = $vendor.'/'.$manifest['target'];
    $original = file_get_contents($target);
    if ($original === false) {
        throw new RuntimeException('Cannot read the pdfparser patch target.');
    }
    $hash = hash('sha256', $original);
    if (hash_equals($manifest['patched_sha256'], $hash)) {
        echo "pdfparser 2.13.1 bfrange patch already applied.\n";
        exit(0);
    }
    if (! hash_equals($manifest['original_sha256'], $hash)) {
        throw new RuntimeException('Unexpected Font.php content; refusing to modify it.');
    }
    $patch = file_get_contents($root.'/patches/pdfparser/2.13.1-bfrange.patch');
    if ($patch === false || ! hash_equals($manifest['patch_sha256'], hash('sha256', $patch))) {
        throw new RuntimeException('The reviewed patch checksum does not match.');
    }
    // Strict unified-diff application: exact context and counts, no fuzzy match.
    $lines = explode("\n", $original);
    $diff = explode("\n", rtrim($patch, "\n"));
    if (array_shift($diff) !== '--- a/src/Smalot/PdfParser/Font.php'
        || array_shift($diff) !== '+++ b/src/Smalot/PdfParser/Font.php') {
        throw new RuntimeException('Unexpected patch target.');
    }
    $result = [];
    $cursor = 0;
    $index = 0;
    while ($index < count($diff)) {
        if (! preg_match('/^@@ -(\d+),(\d+) \+(\d+),(\d+) @@$/', $diff[$index++], $hunk)) {
            throw new RuntimeException('Invalid patch hunk.');
        }
        $start = (int) $hunk[1] - 1;
        if ($start < $cursor || $start > count($lines)) {
            throw new RuntimeException('Invalid patch position.');
        }
        while ($cursor < $start) {
            $result[] = $lines[$cursor++];
        }
        if (count($result) !== (int) $hunk[3] - 1) {
            throw new RuntimeException('Invalid destination position.');
        }
        $oldCount = 0;
        $newCount = 0;
        while ($index < count($diff) && ! str_starts_with($diff[$index], '@@ ')) {
            $line = $diff[$index++];
            $kind = $line[0] ?? '';
            $text = substr($line, 1);
            if ($kind === ' ' || $kind === '-') {
                if (($lines[$cursor] ?? null) !== $text) {
                    throw new RuntimeException('Patch context does not match.');
                }
                $cursor++;
                $oldCount++;
            }
            if ($kind === ' ' || $kind === '+') {
                $result[] = $text;
                $newCount++;
            } elseif ($kind !== '-') {
                throw new RuntimeException('Invalid patch line.');
            }
        }
        if ($oldCount !== (int) $hunk[2] || $newCount !== (int) $hunk[4]) {
            throw new RuntimeException('Patch line counts do not match.');
        }
    }
    $patched = implode("\n", array_merge($result, array_slice($lines, $cursor)));
    if (! hash_equals($manifest['patched_sha256'], hash('sha256', $patched))) {
        throw new RuntimeException('Patched content checksum does not match.');
    }
    $temporary = $target.'.patch-'.bin2hex(random_bytes(6));
    try {
        if (file_put_contents($temporary, $patched, LOCK_EX) !== strlen($patched)) {
            throw new RuntimeException('Cannot write patched content.');
        }
        if (! chmod($temporary, fileperms($target) & 0777) || ! rename($temporary, $target)) {
            throw new RuntimeException('Cannot publish patched content.');
        }
    } finally {
        if (is_file($temporary)) {
            unlink($temporary);
        }
    }
    echo "Applied pdfparser 2.13.1 bfrange patch (verified SHA-256).\n";
} catch (Throwable $exception) {
    fwrite(STDERR, 'pdfparser patch failed: '.$exception->getMessage()."\n");
    exit(1);
}
