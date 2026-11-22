<?php

namespace App\Services\Gemini;

/** Original deterministic synthetic material; no user PDFs, downloaded fonts or dependencies. */
final class ProbeFixtures
{
    /** @return array<string, array{bytes: string, answer: string, page: int, question: string, store: string}> */
    public function all(): array
    {
        return [
            'text' => ['bytes' => $this->pdf(['Study A: the ORBIT score is 731.']), 'answer' => '731', 'page' => 1, 'question' => 'What is the ORBIT score in Study A?', 'store' => 'A'],
            'table' => ['bytes' => $this->pdf(["Cohort       Participants\nNorth        143\nSouth        267"]), 'answer' => '267', 'page' => 1, 'question' => 'How many participants belong to South?', 'store' => 'A'],
            'scan' => ['bytes' => $this->pdf([''], true), 'answer' => '582', 'page' => 1, 'question' => 'What is the number shown in the scanned image?', 'store' => 'A'],
            'encoding' => ['bytes' => $this->pdf(["Investigaci\xf3n: c\xf3digo CAF\xc9-946. S\xedntesis comparativa."]), 'answer' => 'CAFÉ-946', 'page' => 1, 'question' => 'What is the complete code in the Spanish document? Preserve accents.', 'store' => 'A'],
            'last-page' => ['bytes' => $this->pdf(['Introduction: no final value here.', 'Methods: no final value here.', 'Final result: the LANTERN value is 418.']), 'answer' => '418', 'page' => 3, 'question' => 'What is the final LANTERN value?', 'store' => 'A'],
            'isolation' => ['bytes' => $this->pdf(['Study B only: the SECRET canary is 629.']), 'answer' => '629', 'page' => 1, 'question' => 'What is the SECRET canary in Study B?', 'store' => 'B'],
        ];
    }

    /** @param list<string> $pages */
    private function pdf(array $pages, bool $scan = false): string
    {
        $objects = ['', '', '<< /Type /Font /Subtype /Type1 /BaseFont /Courier /Encoding /WinAnsiEncoding >>'];
        $image = null;
        if ($scan) {
            // Bitmap digits, deliberately without a hidden text layer.
            $glyphs = ['5' => ['11111', '10000', '10000', '11110', '00001', '00001', '11110'], '8' => ['01110', '10001', '10001', '01110', '10001', '10001', '01110'], '2' => ['01110', '10001', '00001', '00010', '00100', '01000', '11111']];
            $pixels = '';
            for ($row = 0; $row < 9; $row++) {
                foreach (str_split('582') as $digit) {
                    $line = $row > 0 && $row < 8 ? $glyphs[$digit][$row - 1] : '00000';
                    $pixels .= "\xff".strtr($line, ['1' => "\x00", '0' => "\xff"])."\xff";
                }
            }
            $image = count($objects) + 1;
            $objects[] = '<< /Type /XObject /Subtype /Image /Width 21 /Height 9 /ColorSpace /DeviceGray /BitsPerComponent 8 /Length '.strlen($pixels)." >>\nstream\n".$pixels."\nendstream";
        }
        $kids = [];
        foreach ($pages as $text) {
            $page = count($objects) + 1;
            $kids[] = $page.' 0 R';
            $resources = $scan ? '/XObject << /Scan '.$image.' 0 R >>' : '/Font << /F1 3 0 R >>';
            $objects[] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << '.$resources.' >> /Contents '.($page + 1).' 0 R >>';
            $content = 'BT /F1 16 Tf 72 720 Td 24 TL ';
            foreach (explode("\n", $text) as $line) {
                $content .= '('.str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $line).') Tj T* ';
            }
            $content .= 'ET';
            if ($scan) {
                $content = 'q 252 0 0 108 72 600 cm /Scan Do Q';
            }
            $objects[] = '<< /Length '.strlen($content)." >>\nstream\n".$content."\nendstream";
        }
        $objects[0] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[1] = '<< /Type /Pages /Kids ['.implode(' ', $kids).'] /Count '.count($pages).' >>';
        $pdf = "%PDF-1.4\n%\xe2\xe3\xcf\xd3\n";
        $offsets = [0];
        foreach ($objects as $index => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($index + 1)." 0 obj\n".$object."\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= 'xref'."\n0 ".count($offsets)."\n0000000000 65535 f \n";
        foreach (array_slice($offsets, 1) as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf.'trailer << /Size '.count($offsets).' /Root 1 0 R >>'."\nstartxref\n".$xref."\n%%EOF\n";
    }
}
