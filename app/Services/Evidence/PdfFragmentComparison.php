<?php

namespace App\Services\Evidence;

use Smalot\PdfParser\Config;
use Smalot\PdfParser\Parser;
use Throwable;

final class PdfFragmentComparison
{
    /** Literal comparison after whitespace normalization; never semantic verification.
     * @return array{status: string, local_pages: list<int>}
     */
    public function compare(string $bytes, string $sha256, string $fragment, ?int $providerPage): array
    {
        $failure = ['status' => 'local_unverifiable', 'local_pages' => []];
        if (strlen($bytes) > (int) config('documents.max_file_size_kb') * 1024
            || ! hash_equals($sha256, hash('sha256', $bytes))) {
            return ['status' => 'original_mismatch', 'local_pages' => []];
        }
        try {
            $settings = new Config;
            $settings->setDecodeMemoryLimit((int) config('documents.probe.max_decoded_stream_bytes'));
            $settings->setMaxNestingDepth((int) config('documents.probe.max_nesting_depth'));
            $settings->setRetainImageContent(false);
            $parser = new Parser([], $settings);
            $warnings = false;
            set_error_handler(static function () use (&$warnings): bool {
                $warnings = true;

                return true;
            });
            try {
                $pages = $parser->parseContent($bytes)->getPages();
                $needle = $this->normalize($fragment);
                $matches = [];
                foreach ($pages as $index => $page) {
                    if ($needle !== '' && str_contains($this->normalize($page->getText()), $needle)) {
                        $matches[] = $index + 1;
                    }
                }
                if ($warnings) {
                    return $failure;
                }
            } finally {
                restore_error_handler();
            }

            return ['status' => $matches === [] ? 'fragment_not_located'
                : ($providerPage === null ? 'located_page_unavailable'
                    : (in_array($providerPage, $matches, true) ? 'page_matches' : 'page_discordant')),
                'local_pages' => $matches];
        } catch (Throwable) {
            return $failure;
        }
    }

    private function normalize(string $text): string
    {
        return trim(preg_replace('/[\s\p{Z}\x{FEFF}]+/u', ' ', $text) ?? '');
    }
}
