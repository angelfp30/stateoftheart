<?php

namespace App\Services\Evidence;

use App\Services\Documents\PdfInspector;
use RuntimeException;
use Throwable;

final class PdfFragmentComparison
{
    public function __construct(private readonly PdfInspector $inspector = new PdfInspector) {}

    /** Literal comparison within unambiguous segments of original physical pages.
     * @return array{status: string, local_pages: list<int>}
     */
    public function compare(string $bytes, string $sha256, string $fragment, ?int $providerPage): array
    {
        $failure = ['status' => 'local_unverifiable', 'local_pages' => []];
        if (strlen($bytes) > (int) config('documents.max_file_size_kb') * 1024
            || ! hash_equals($sha256, hash('sha256', $bytes))) {
            return ['status' => 'original_mismatch', 'local_pages' => []];
        }
        $path = null;
        try {
            $needle = $this->normalize($fragment);
            if ($needle === null || str_contains($fragment, "\xef\xbf\xbd")) {
                return $failure;
            }
            $path = tempnam(sys_get_temp_dir(), 'sota-evidence-');
            if ($path === false || ! chmod($path, 0600) || file_put_contents($path, $bytes) !== strlen($bytes)) {
                throw new RuntimeException('Local comparison unavailable.');
            }
            $result = $this->inspector->inspect($path, (int) config('documents.max_file_size_kb') * 1024,
                (int) config('documents.probe.max_decoded_stream_bytes'), (int) config('documents.probe.max_nesting_depth'),
                withText: true, budgetSeconds: max(0, (float) config('documents.probe.timeout_seconds') - 1));
            if ($result['structure'] !== 'valid_by_local_parser' || $result['text_diagnostic'] === 'error') {
                return $failure;
            }
            $matches = self::matches($result['_pages'], $needle);

            return ['status' => $matches === [] ? 'fragment_not_located'
                : ($providerPage === null ? 'located_page_unavailable'
                    : (in_array($providerPage, $matches, true) ? 'page_matches' : 'page_discordant')),
                'local_pages' => $matches];
        } catch (Throwable) {
            return $failure;
        } finally {
            if (is_string($path)) {
                @unlink($path);
            }
        }
    }

    /** Replacement characters are barriers, never deleted or joined across.
     * @param  list<string>  $pages
     * @return list<int>
     */
    public static function matches(array $pages, string $needle): array
    {
        if ($needle === '' || str_contains($needle, "\xef\xbf\xbd") || preg_replace('/./us', '', $needle) === null) {
            return [];
        }
        $matches = [];
        foreach ($pages as $index => $page) {
            foreach (explode("\xef\xbf\xbd", $page) as $segment) {
                $normalized = preg_replace('/[\s\p{Z}\x{FEFF}]+/u', ' ', $segment);
                if ($normalized !== null && str_contains(trim($normalized), $needle)) {
                    $matches[] = $index + 1;
                    break;
                }
            }
        }

        return $matches;
    }

    private function normalize(string $text): ?string
    {
        $normalized = preg_replace('/[\s\p{Z}\x{FEFF}]+/u', ' ', $text);

        return $normalized === null ? null : trim($normalized);
    }
}
