<?php

namespace App\Services\Documents;

use Composer\InstalledVersions;
use RuntimeException;
use Smalot\PdfParser\Config;
use Smalot\PdfParser\Parser;
use Smalot\PdfParser\RawData\RawDataParser;
use Throwable;

class PdfInspector
{
    public function __construct(private readonly PopplerPdfText $poppler = new PopplerPdfText) {}

    /** @return array<string, mixed> */
    public function inspect(string $path, int $maxBytes, int $decodeBytes, int $maxDepth, bool $withText = false, float $budgetSeconds = 14): array
    {
        $deadline = hrtime(true) / 1e9 + min(14, max(0, $budgetSeconds));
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
        $result['mime'] = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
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

        $filters = new PdfCompatibilityFilters;
        $warnings = [];
        $phase = 'parse';
        $texts = [];
        $encodingFailure = false;
        set_error_handler(function (int $severity, string $message, string $file) use (&$warnings, &$phase, $filters): bool {
            // Only this exact known decoder diagnostic may request independent fallback.
            $warnings[] = $filters->knownFlateProbe && self::compatibleWarning($phase, $severity, $message, $file);

            return true;
        });
        try {
            $config = new Config;
            $config->setRetainImageContent(false);
            $config->setDecodeMemoryLimit($decodeBytes);
            $config->setMaxNestingDepth($maxDepth);
            $parser = new class($config, $filters) extends Parser
            {
                public function __construct(Config $config, PdfCompatibilityFilters $filters)
                {
                    parent::__construct([], $config);
                    $this->rawDataParser = new class($config, $filters) extends RawDataParser
                    {
                        public function __construct(Config $config, PdfCompatibilityFilters $filters)
                        {
                            parent::__construct([], $config);
                            $this->filterHelper = $filters;
                        }
                    };
                }
            };
            $document = $parser->parseFile($path);
            $pages = $document->getPages();
            $result['pages'] = count($pages);
            if ($pages === []) {
                return array_replace($result, ['structure' => 'inconclusive', 'reason' => 'local_no_readable_pages']);
            }
            $result['structure'] = 'valid_by_local_parser';
            $phase = 'text';
            try {
                $characters = 0;
                foreach ($pages as $page) {
                    $text = $page->getText();
                    $normalized = preg_replace('/[\s\p{Z}\x{FEFF}]+/u', '', $text);
                    if ($normalized === null) {
                        $encodingFailure = preg_last_error() === PREG_BAD_UTF8_ERROR;
                        throw new RuntimeException('Local text encoding is unsupported.');
                    }
                    $characters += mb_strlen($normalized, 'UTF-8');
                    $texts[] = $text;
                }
                $result['text_characters'] = $characters;
                $result['text_diagnostic'] = $characters > 0 ? 'recovered' : 'not_recovered';
            } catch (Throwable) {
                $texts = [];
                $result['text_diagnostic'] = 'error';
                $result['reason'] = 'local_text_extraction_failed';
            }
            if ($warnings !== []) {
                $result['parser_warnings'] = true;
                $result['structure'] = 'inconclusive';
                $result['reason'] = 'local_parser_warning';
                $result['text_diagnostic'] = 'error';
                $result['text_characters'] = null;
                $texts = [];
            }
        } catch (Throwable $exception) {
            $encrypted = str_contains(strtolower($exception->getMessage()), 'secured')
                || str_contains(strtolower($exception->getMessage()), 'encrypt');

            return array_replace($result, ['structure' => 'inconclusive', 'text_diagnostic' => 'error',
                'parser_warnings' => $warnings !== [], 'reason' => $encrypted ? 'encryption_not_supported' : 'local_parser_failed']);
        } finally {
            restore_error_handler();
        }

        // Never override failed preflight, encryption, parser exception or an unclassified warning.
        if (($encodingFailure && $warnings === []) || ($warnings !== [] && ! in_array(false, $warnings, true))) {
            $result['primary_reason'] = $result['reason'];
            try {
                $native = $this->poppler->extract($path, $result['pages'], min($decodeBytes, 16777216), $deadline);
                clearstatcache(true, $path);
                if (filesize($path) !== $result['bytes'] || hash_file('sha256', $path) !== $result['sha256']) {
                    throw new RuntimeException('poppler_original_changed');
                }
                $texts = $native['pages'];
                $characters = 0;
                foreach ($texts as $text) {
                    $characters += mb_strlen((string) preg_replace('/[\s\p{Z}\x{FEFF}]+/u', '', $text), 'UTF-8');
                }
                $result = array_replace($result, ['structure' => 'valid_by_local_parser',
                    'text_diagnostic' => $characters > 0 ? 'recovered' : 'not_recovered', 'text_characters' => $characters,
                    'reason' => $native['replacements'] > 0 ? 'local_text_replacements' : 'local_poppler_recovered',
                    'parser_version' => 's'.ltrim((string) $result['parser_version'], 'v').'+p'.$native['version'],
                    'replacement_characters' => $native['replacements']]);
            } catch (Throwable $exception) {
                $texts = [];
                $result['fallback_reason'] = preg_match('/\Apoppler_[a-z_]+\z/', $exception->getMessage()) === 1
                    ? $exception->getMessage() : 'poppler_failed';
            }
        }
        if ($texts !== []) {
            $replacements = array_sum(array_map(fn (string $text): int => substr_count($text, "\xef\xbf\xbd"), $texts));
            if ($replacements > 0) {
                $result['replacement_characters'] = $replacements;
                $result['reason'] = 'local_text_replacements';
            }
        }
        if ($withText) {
            $result['_pages'] = $texts;
        }

        return $result;
    }

    private static function compatibleWarning(string $phase, int $severity, string $message, string $file): bool
    {
        return $phase === 'parse' && $severity === E_WARNING && $message === 'gzuncompress(): data error'
            && str_ends_with(str_replace('\\', '/', $file), '/smalot/pdfparser/src/Smalot/PdfParser/RawData/FilterHelper.php');
    }
}
