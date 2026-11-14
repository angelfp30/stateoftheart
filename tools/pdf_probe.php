<?php

// F1.1 technical probe only: no HTTP endpoints, database access or stored text.
use Composer\InstalledVersions;
use Illuminate\Contracts\Console\Kernel;
use Smalot\PdfParser\Config;
use Smalot\PdfParser\Parser;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

require dirname(__DIR__).'/vendor/autoload.php';

/** @return array<string, mixed> */
function inspectLocalPdf(string $path, int $maxBytes, int $decodeBytes, int $maxDepth): array
{
    $result = [
        'name' => basename($path),
        'structure' => 'not_checked',
        'text_diagnostic' => 'not_checked',
        'reason' => null,
        'bytes' => null,
        'sha256' => null,
        'mime' => null,
        'pages' => null,
        'text_characters' => null,
        'parser_warnings' => false,
        'gemini_processing' => 'not_tested',
        'parser_version' => InstalledVersions::getPrettyVersion('smalot/pdfparser'),
    ];

    if (! class_exists(Parser::class) || ! class_exists(Config::class)) {
        return array_replace($result, ['structure' => 'inconclusive', 'reason' => 'parser_unavailable']);
    }

    if (! is_file($path) || ! is_readable($path)) {
        return array_replace($result, ['reason' => 'unreadable_file']);
    }

    $size = filesize($path);
    $result['bytes'] = $size;

    if ($size === false || $size === 0) {
        return array_replace($result, ['structure' => 'invalid', 'reason' => 'empty_file']);
    }

    if ($size > $maxBytes) {
        return array_replace($result, ['reason' => 'file_size_limit']);
    }

    $result['sha256'] = hash_file('sha256', $path);
    $result['mime'] = (new finfo(FILEINFO_MIME_TYPE))->file($path);
    $handle = fopen($path, 'rb');

    if ($handle === false) {
        return array_replace($result, ['reason' => 'unreadable_file']);
    }

    try {
        $head = fread($handle, 1024);
        fseek($handle, max(0, $size - 65536));
        $tail = stream_get_contents($handle);

        if ($head === false || $tail === false) {
            return array_replace($result, ['reason' => 'unreadable_file']);
        }

        if (! preg_match('/%PDF-(?:1\.[0-7]|2\.0)\b/', $head)) {
            return array_replace($result, ['structure' => 'invalid', 'reason' => 'pdf_header_missing']);
        }

        if (! str_contains($tail, '%%EOF')) {
            return array_replace($result, ['structure' => 'invalid', 'reason' => 'pdf_eof_missing']);
        }

        // Recognize classic xref tables and xref streams. This is a preflight,
        // not a complete PDF validator or a replacement for the parser.
        if (! preg_match_all('/startxref\s+(\d+)\s+%%EOF/', $tail, $matches)) {
            return array_replace($result, ['structure' => 'inconclusive', 'reason' => 'xref_unrecognized']);
        }

        $xref = (int) end($matches[1]);

        if ($xref < 1 || $xref >= $size) {
            return array_replace($result, ['structure' => 'invalid', 'reason' => 'xref_offset_invalid']);
        }

        fseek($handle, $xref);
        $xrefHead = fread($handle, 128);

        if ($xrefHead === false || ! preg_match('/^(?:xref\b|\d+\s+\d+\s+obj\b)/', $xrefHead)) {
            return array_replace($result, ['structure' => 'invalid', 'reason' => 'xref_offset_invalid']);
        }
    } finally {
        fclose($handle);
    }

    $warnings = false;
    set_error_handler(function (int $severity, string $message) use (&$warnings): bool {
        // Do not print parser messages, document text or private paths.
        $warnings = true;

        return true;
    });

    try {
        $config = new Config;
        $config->setRetainImageContent(false);
        $config->setDecodeMemoryLimit($decodeBytes);
        $config->setMaxNestingDepth($maxDepth);
        $document = (new Parser([], $config))->parseFile($path);
        $pages = $document->getPages();
        $result['pages'] = count($pages);

        if ($pages === []) {
            return array_replace($result, ['structure' => 'inconclusive', 'reason' => 'local_no_readable_pages']);
        }

        $result['structure'] = 'valid_by_local_parser';

        try {
            $characters = 0;
            foreach ($pages as $page) {
                $text = preg_replace('/[\s\p{Z}\x{FEFF}]+/u', '', $page->getText());
                if ($text === null) {
                    throw new RuntimeException('Local text encoding is unsupported.');
                }
                $characters += mb_strlen($text, 'UTF-8');
            }
            $result['text_characters'] = $characters;
            $result['text_diagnostic'] = $characters > 0 ? 'recovered' : 'not_recovered';
        } catch (Throwable) {
            // A local extraction error does not make a parsed PDF invalid.
            $result['text_diagnostic'] = 'error';
            $result['reason'] = 'local_text_extraction_failed';
        }

        if ($warnings) {
            $result['parser_warnings'] = true;
            $result['structure'] = 'inconclusive';
            $result['reason'] = 'local_parser_warning';
            $result['text_diagnostic'] = 'error';
            $result['text_characters'] = null;
        }

        return $result;
    } catch (Throwable $exception) {
        $encrypted = str_contains(strtolower($exception->getMessage()), 'secured')
            || str_contains(strtolower($exception->getMessage()), 'encrypt');

        return array_replace($result, [
            'structure' => 'inconclusive',
            'text_diagnostic' => 'error',
            'parser_warnings' => $warnings,
            'reason' => $encrypted ? 'encryption_not_supported' : 'local_parser_failed',
        ]);
    } finally {
        restore_error_handler();
    }
}

if (($argv[1] ?? '') === '--worker') {
    if (count($argv) !== 6) {
        exit(2);
    }

    $started = hrtime(true);
    $result = inspectLocalPdf($argv[2], (int) $argv[3], (int) $argv[4], (int) $argv[5]);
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
    $process = new Process([
        PHP_BINARY, '-d', 'memory_limit='.$memory.'M', '-d', 'display_errors=stderr',
        __FILE__, '--worker', $path, (string) $maxBytes, (string) $decodeBytes, (string) $maxDepth,
    ], dirname(__DIR__), null, null, $timeout);

    $failure = null;
    try {
        $process->run();
    } catch (ProcessTimedOutException) {
        $failure = 'local_timeout';
    }

    $result = json_decode($process->getOutput(), true);
    if ($failure !== null || ! $process->isSuccessful() || ! is_array($result)) {
        $result = [
            'name' => basename($path),
            'structure' => 'inconclusive',
            'text_diagnostic' => 'error',
            'reason' => $failure ?? 'local_worker_failed',
            'gemini_processing' => 'not_tested',
        ];
    }

    echo json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE).PHP_EOL;
    if ($result['structure'] === 'invalid' || ($result['reason'] ?? null) === 'file_size_limit') {
        $exitCode = max($exitCode, 1);
    } elseif (! in_array($result['structure'], ['valid_by_local_parser'], true)) {
        $exitCode = 2;
    }
}
exit($exitCode);
