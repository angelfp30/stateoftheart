<?php

namespace App\Services\Documents;

use RuntimeException;

/** Original-preserving fallback; no kernel, dotenv, database or provider transport. */
class PopplerPdfText
{
    public function __construct(private readonly BoundedPdfProcess $process = new BoundedPdfProcess) {}

    /** @return array{pages:list<string>,version:string,replacements:int} */
    public function extract(string $path, int $expectedPages, int $maxOutput, float $deadline): array
    {
        $original = realpath($path);
        if ($original === false || ! is_file($original) || ! is_readable($original)) {
            throw new RuntimeException('poppler_original_unavailable');
        }
        $path = $original;
        $versions = [];
        foreach (['pdfinfo', 'pdftotext'] as $tool) {
            $r = $this->process->run('/usr/bin/'.$tool, ['-v'], $deadline, 4096);
            $banner = $r['stdout'].$r['stderr'];
            if (! str_contains($banner, 'The Poppler Developers')
                || preg_match('/\A'.preg_quote($tool, '/').' version ([0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3})\R/', $banner, $m) !== 1) {
                throw new RuntimeException('poppler_not_poppler');
            }
            $versions[] = $m[1];
        }
        if ($versions[0] !== $versions[1]) {
            throw new RuntimeException('poppler_version_mismatch');
        }
        $info = $this->process->run('/usr/bin/pdfinfo', ['-isodates', $path], $deadline, 65536);
        if ($info['stderr'] !== '' || preg_match_all('/^Pages:\s+([1-9][0-9]*)\s*$/m', $info['stdout'], $pages) !== 1
            || (int) $pages[1][0] !== $expectedPages || $expectedPages < 1
            || preg_match_all('/^Encrypted:\s+([^\r\n]+)$/m', $info['stdout'], $encryption) !== 1
            || trim($encryption[1][0]) !== 'no'
            || preg_match_all('/^PDF version:\s+([^\r\n]+)$/m', $info['stdout'], $version) !== 1
            || preg_match('/\A(?:1\.[0-7]|2\.0)\z/', trim($version[1][0])) !== 1) {
            throw new RuntimeException('poppler_metadata_rejected');
        }
        $text = $this->process->run('/usr/bin/pdftotext', ['-enc', 'UTF-8', '-eol', 'unix', $path, '-'], $deadline, $maxOutput);

        return self::pages($text['stdout'], $text['stderr'], $expectedPages, $maxOutput, $versions[0]);
    }

    /** @return array{pages:list<string>,version:string,replacements:int} */
    public static function pages(string $text, string $stderr, int $expected, int $maxBytes, string $version): array
    {
        if ($stderr !== '' || strlen($text) > $maxBytes || preg_match('//u', $text) !== 1
            || preg_replace('/./us', '', $text) === null || ! str_ends_with($text, "\f")) {
            throw new RuntimeException('poppler_text_rejected');
        }
        $pages = explode("\f", substr($text, 0, -1));
        if ($expected < 1 || count($pages) !== $expected) {
            throw new RuntimeException('poppler_page_mismatch');
        }

        return ['pages' => $pages, 'version' => $version, 'replacements' => substr_count($text, "\xef\xbf\xbd")];
    }
}
