<?php

use App\Services\Documents\PdfInspector;
use App\Services\Documents\PdfProbe;
use Illuminate\Contracts\Console\Kernel;

require dirname(__DIR__).'/vendor/autoload.php';
if (($argv[1] ?? '') === '--worker') {
    if (! in_array(count($argv), [6, 7], true)) {
        exit(2);
    }

    $started = hrtime(true);
    $result = (new PdfInspector)->inspect($argv[2], (int) $argv[3], (int) $argv[4], (int) $argv[5], budgetSeconds: isset($argv[6]) ? (float) $argv[6] : 14);
    $result['duration_ms'] = round((hrtime(true) - $started) / 1000000, 2);
    $result['peak_memory_bytes'] = memory_get_peak_usage(true);
    echo json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE).PHP_EOL;
    exit(0);
}

if (count($argv) < 2 || in_array('--help', $argv, true)) {
    echo 'Usage: php tools/pdf_probe.php file.pdf [other.pdf ...]'.PHP_EOL;
    echo 'JSON lines; exit 0: local parse completed, 1: invalid/size limit, 2: inconclusive/technical issue.'.PHP_EOL;
    exit(count($argv) < 2 ? 2 : 0);
}

$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$maxBytes = (int) config('documents.max_file_size_kb') * 1024;
$timeout = (float) config('documents.probe.timeout_seconds');
$memory = (int) config('documents.probe.memory_limit_mb');
$decodeBytes = (int) config('documents.probe.max_decoded_stream_bytes');
$maxDepth = (int) config('documents.probe.max_nesting_depth');

if (min($maxBytes, $timeout, $memory, $decodeBytes, $maxDepth) <= 0) {
    fwrite(STDERR, 'PDF probe configuration must contain positive limits.'.PHP_EOL);
    exit(2);
}

$exitCode = 0;
foreach (array_slice($argv, 1) as $path) {
    $result = app(PdfProbe::class)->inspect($path);

    echo json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE).PHP_EOL;
    if ($result['structure'] === 'invalid' || ($result['reason'] ?? null) === 'file_size_limit') {
        $exitCode = max($exitCode, 1);
    } elseif (! in_array($result['structure'], ['valid_by_local_parser'], true)) {
        $exitCode = 2;
    }
}
exit($exitCode);
