<?php

namespace Tests\Support;

/**
 * Synthetic PDFs owned by this project; no downloaded papers or user data.
 * Offsets, stream lengths and (for one sample) Standard Security R2 encryption
 * are generated from bytes instead of checking binary fixtures into Git.
 */
final class PdfFixtureFactory
{
    /** Small portable scientific fixture, separate from the privately approved corpus. */
    public static function scientificText(string $text): string
    {
        $content = 'BT /F1 10 Tf 40 750 Td 14 TL ';
        foreach (explode("\n", wordwrap($text, 85, "\n")) as $line) {
            $line = mb_convert_encoding($line, 'Windows-1252', 'UTF-8');
            $content .= '('.str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $line).') Tj T* ';
        }
        $content .= 'ET';

        return self::serialize([
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 5 0 R >> >> /Contents 4 0 R >>',
            '<< /Length '.strlen($content)." >>\nstream\n".$content."\nendstream",
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
        ]);
    }

    public static function make(string $kind, int $paddingBytes = 0): string
    {
        if ($kind === 'fake') {
            return 'This is not a PDF, even if its filename ends in .pdf.';
        }
        if ($kind === 'empty') {
            return '';
        }

        $content = 'BT /F1 12 Tf 72 720 Td (Course research: comparable evidence.) Tj ET';
        $resources = '/Font << /F1 5 0 R >>';
        $extra = '';
        if ($kind === 'scan') {
            $content = 'q 128 0 0 128 72 600 cm /Im1 Do Q';
            $resources .= ' /XObject << /Im1 6 0 R >>';
            $pixels = self::compress(str_repeat("\x80", 64));
            $extra = '<< /Type /XObject /Subtype /Image /Width 8 /Height 8 /ColorSpace /DeviceGray /BitsPerComponent 8 /Filter /FlateDecode /Length '.strlen($pixels)." >>\nstream\n".$pixels."\nendstream";
        } elseif (in_array($kind, ['cmap-compact', 'cmap-spaced'], true)) {
            $content = 'BT /F1 12 Tf 72 720 Td <010203> Tj ET';
            // Synthetic ligature mapping. A closing array delimiter needs no
            // trailing space before endbfrange (upstream issue #832).
            $resources = '/Font << /F1 5 0 R >>';
            $cmap = "/CIDInit /ProcSet findresource begin\n12 dict begin\nbegincmap\n"
                ."/CIDSystemInfo << /Registry (Synthetic) /Ordering (Unicode) /Supplement 0 >> def\n"
                ."/CMapName /Synthetic def\n/CMapType 2 def\n1 begincodespacerange\n<00> <FF>\nendcodespacerange\n"
                ."1 beginbfrange\n<01> <03> [<0041> <00660066> <0043> ]"
                .($kind === 'cmap-spaced' ? "\n" : '')."endbfrange\nendcmap\nCMapName currentdict /CMap defineresource pop\nend\nend";
            $extra = '<< /Length '.strlen($cmap)." >>\nstream\n".$cmap."\nendstream";
        } elseif ($kind === 'blank') {
            $content = '';
        } elseif ($kind === 'accented') {
            $content = 'BT /F1 12 Tf 72 720 Td (Investigaci\\363n y comparaci\\363n.) Tj ET';
        } elseif ($kind === 'expansion') {
            $content = str_repeat(' ', 20 * 1024 * 1024);
        }

        $streamFilter = '';
        if (in_array($kind, ['compressed', 'expansion'], true)) {
            $content = self::compress($content);
            $streamFilter = '/Filter /FlateDecode ';
        }

        $trailer = '';
        if ($kind === 'encrypted') {
            $padding = hex2bin('28bf4e5e4e758a4164004e56fffa01082e2e00b6d0683e802f0ca9fe6453697a');
            if ($padding === false) {
                throw new \RuntimeException('Invalid fixture encryption padding.');
            }
            $pad = fn (string $password): string => substr($password.$padding, 0, 32);
            $ownerKey = substr(md5($pad('fixture-owner'), true), 0, 5);
            $owner = self::rc4($ownerKey, $pad('fixture-reader'));
            $id = md5('F1.1 synthetic encrypted PDF', true);
            $key = substr(md5($pad('fixture-reader').$owner.pack('V', 0xFFFFFFFC).$id, true), 0, 5);
            $user = self::rc4($key, $padding);
            $objectKey = substr(md5($key."\x04\x00\x00\x00\x00", true), 0, 10);
            $content = self::rc4($objectKey, $content);
            $extra = '<< /Filter /Standard /V 1 /R 2 /Length 40 /O <'.bin2hex($owner).'> /U <'.bin2hex($user).'> /P -4 >>';
            $trailer = '/Encrypt 6 0 R /ID [<'.bin2hex($id).'><'.bin2hex($id).'>]';
        }

        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << '.$resources.' >> /Contents 4 0 R >>',
            '<< '.$streamFilter.'/Length '.strlen($content)." >>\nstream\n".$content."\nendstream",
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding'
                .(in_array($kind, ['cmap-compact', 'cmap-spaced'], true) ? ' /ToUnicode 6 0 R' : '').' >>',
        ];
        if ($extra !== '') {
            $objects[] = $extra;
        }
        if ($kind === 'multipage') {
            $objects[1] = '<< /Type /Pages /Kids [3 0 R 6 0 R] /Count 2 >>';
            $objects[] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << '.$resources.' >> /Contents 4 0 R >>';
        }
        $pdf = "%PDF-1.4\n%\xe2\xe3\xcf\xd3\n";
        if ($paddingBytes > 0) {
            $pdf .= '%'.str_repeat('P', $paddingBytes)."\n";
        }
        $offsets = [0];
        foreach ($objects as $index => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($index + 1)." 0 obj\n".$object."\nendobj\n";
        }
        $xref = strlen($pdf);
        if ($kind === 'xref-stream') {
            $entries = chr(0).pack('Nn', 0, 65535);
            foreach ([...array_slice($offsets, 1), $xref] as $offset) {
                $entries .= chr(1).pack('Nn', $offset, 0);
            }
            $entries = self::compress($entries);
            $pdf = str_replace('%PDF-1.4', '%PDF-1.5', $pdf);
            $pdf .= '6 0 obj << /Type /XRef /Size 7 /Root 1 0 R /W [1 4 2] /Filter /FlateDecode /Length '.strlen($entries)." >>\nstream\n".$entries."\nendstream\nendobj\nstartxref\n".$xref."\n%%EOF\n";

            return $pdf;
        }
        $pdf .= "xref\n0 ".count($offsets)."\n0000000000 65535 f \n";
        foreach (array_slice($offsets, 1) as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }
        $pdf .= 'trailer << /Size '.count($offsets).' /Root 1 0 R '.$trailer." >>\nstartxref\n".$xref."\n%%EOF\n";

        if ($kind === 'incremental') {
            $objectOffset = strlen($pdf);
            $pdf .= "1 0 obj\n<< /Type /Catalog /Pages 2 0 R /Lang (en-US) >>\nendobj\n";
            $newXref = strlen($pdf);
            $pdf .= "xref\n1 1\n".sprintf("%010d 00000 n \n", $objectOffset);
            $pdf .= 'trailer << /Size 6 /Root 1 0 R /Prev '.$xref." >>\nstartxref\n".$newXref."\n%%EOF\n";
        }

        return match ($kind) {
            'truncated' => substr($pdf, 0, -25),
            'bad-xref' => str_replace("startxref\n".$xref, "startxref\n1", $pdf),
            default => $pdf,
        };
    }

    /** Synthetic CMap entries, used to check exact Unicode and hostile ranges. */
    public static function cmap(string $entries, string $glyphs = '010203'): string
    {
        $cmap = "begincmap\n1 begincodespacerange\n<00> <FF>\nendcodespacerange\n"
            ."1 beginbfrange\n".$entries."endbfrange\nendcmap";
        // Rebuild offsets and stream sizes rather than modifying a finished PDF.
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 5 0 R >> >> /Contents 4 0 R >>',
        ];
        $text = 'BT /F1 12 Tf 72 720 Td <'.$glyphs.'> Tj ET';
        $objects[] = '<< /Length '.strlen($text)." >>\nstream\n".$text."\nendstream";
        $objects[] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /ToUnicode 6 0 R >>';
        $objects[] = '<< /Length '.strlen($cmap)." >>\nstream\n".$cmap."\nendstream";

        return self::serialize($objects);
    }

    /** Real compatibility mechanisms, generated without private scientific PDFs. */
    public static function compatibility(string $kind): string
    {
        $content = 'BT /F1 12 Tf 72 720 Td (before and after) Tj ET';
        $font = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>';
        $extraResource = '';
        if ($kind === 'ascii85') {
            $compressed = gzcompress(str_repeat("\0", 64), 0);
            if ($compressed === false) {
                throw new \RuntimeException('Synthetic compression failed.');
            }
            $encoded = '';
            foreach (str_split($compressed, 4) as $part) {
                $size = strlen($part);
                $value = unpack('N', str_pad($part, 4, "\0"))[1];
                if ($size === 4 && $value === 0) {
                    $encoded .= 'z';

                    continue;
                }
                $digits = '';
                for ($i = 0; $i < 5; $i++) {
                    $digits = chr($value % 85 + 33).$digits;
                    $value = intdiv($value, 85);
                }
                $encoded .= substr($digits, 0, $size + 1);
            }
            $encoded .= '~>';
            $extra = '<< /Width 8 /Height 8 /Filter [/ASCII85Decode /FlateDecode] /Length '.strlen($encoded)." >>\nstream\n".$encoded."\nendstream";
            // An auxiliary stream without /Subtype is parsed even with image retention off.
            // It is not referenced as an image; rendering/text must not require its contents.
        } else {
            $destination = match ($kind) {
                'unicode-pair', 'actual-text' => 'D835DC51',
                'unicode-unpaired' => 'D835',
                'replacement' => 'FFFD',
                default => throw new \InvalidArgumentException('Unknown synthetic compatibility case.'),
            };
            $cmap = "/CIDInit /ProcSet findresource begin\n12 dict begin begincmap\n"
                ."/CIDSystemInfo << /Registry (Synthetic) /Ordering (Unicode) /Supplement 0 >> def\n"
                ."/CMapName /Synthetic def /CMapType 2 def\n1 begincodespacerange\n<00> <FF>\nendcodespacerange\n"
                ."2 beginbfchar\n<41> <{$destination}>\n<42> <0042>\nendbfchar\nendcmap\nCMapName currentdict /CMap defineresource pop end end";
            $extra = '<< /Length '.strlen($cmap)." >>\nstream\n".$cmap."\nendstream";
            $font = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /ToUnicode 6 0 R >>';
            $content = 'BT /F1 12 Tf 72 720 Td <4142> Tj ET';
            if ($kind === 'actual-text') {
                $font = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>';
                $content = 'BT /F1 12 Tf 72 720 Td /Span << /ActualText <FEFFD835DC51> >> BDC (x) Tj EMC ET';
            }
        }

        return self::serialize([
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 5 0 R >>'.$extraResource.' >> /Contents 4 0 R >>',
            '<< /Length '.strlen($content)." >>\nstream\n".$content."\nendstream", $font, $extra,
        ]);
    }

    public static function padded(int $bytes): string
    {
        $pdf = self::make('text');
        if ($bytes < strlen($pdf)) {
            throw new \InvalidArgumentException('Target size is smaller than the PDF.');
        }

        // A comment before the objects preserves all streams; rebuild offsets.
        $padding = $bytes - strlen($pdf) - 2;
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $pdf = self::make('text', $padding);
            $difference = $bytes - strlen($pdf);
            if ($difference === 0) {
                return $pdf;
            }
            $padding += $difference;
        }

        throw new \RuntimeException('Cannot generate the exact boundary size.');
    }

    /** @param list<string> $objects */
    private static function serialize(array $objects): string
    {
        $pdf = "%PDF-1.7\n";
        $offsets = [0];
        foreach ($objects as $index => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($index + 1)." 0 obj\n".$object."\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 ".count($offsets)."\n0000000000 65535 f \n";
        foreach (array_slice($offsets, 1) as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf.'trailer << /Size '.count($offsets).' /Root 1 0 R >>'."\nstartxref\n".$xref."\n%%EOF\n";
    }

    private static function compress(string $bytes): string
    {
        $compressed = gzcompress($bytes);
        if ($compressed === false) {
            throw new \RuntimeException('Cannot compress the synthetic fixture.');
        }

        return $compressed;
    }

    private static function rc4(string $key, string $data): string
    {
        $state = range(0, 255);
        $j = 0;
        for ($i = 0; $i < 256; $i++) {
            $j = ($j + $state[$i] + ord($key[$i % strlen($key)])) % 256;
            [$state[$i], $state[$j]] = [$state[$j], $state[$i]];
        }
        $i = $j = 0;
        $output = '';
        for ($n = 0; $n < strlen($data); $n++) {
            $i = ($i + 1) % 256;
            $j = ($j + $state[$i]) % 256;
            [$state[$i], $state[$j]] = [$state[$j], $state[$i]];
            $output .= $data[$n] ^ chr($state[($state[$i] + $state[$j]) % 256]);
        }

        return $output;
    }
}
