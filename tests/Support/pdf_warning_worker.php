<?php

// Isolated test-only instrumentation of a conversion called by the real parser.
// No namespace overrides are loaded into the application or other test processes.

namespace Smalot\PdfParser {
    function iconv(string $from, string $to, string $text): string|false
    {
        $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS);
        $functions = array_column($trace, 'function');
        $GLOBALS['warning_in_get_text'] = in_array('getText', $functions, true);
        $GLOBALS['warning_in_parse_file'] = in_array('parseFile', $functions, true);
        if (($GLOBALS['warning_mode'] ?? '') === 'text-warning') {
            trigger_error('Synthetic text conversion warning; never expose this message.', E_USER_WARNING);
        } elseif (($GLOBALS['warning_mode'] ?? '') === 'text-exception') {
            throw new \RuntimeException('Synthetic text conversion exception.');
        }

        return \iconv($from, $to, $text);
    }
}

namespace {
    use App\Services\Documents\PdfInspector;

    require dirname(__DIR__, 2).'/vendor/autoload.php';
    $GLOBALS['warning_mode'] = $argv[2];
    $result = (new PdfInspector)->inspect($argv[1], 10485760,
        $argv[2] === 'structural-warning' ? 16 : 16777216, 128);
    echo json_encode([
        'result' => $result,
        'warning_in_get_text' => $GLOBALS['warning_in_get_text'] ?? false,
        'warning_in_parse_file' => $GLOBALS['warning_in_parse_file'] ?? false,
    ], JSON_THROW_ON_ERROR);
}
