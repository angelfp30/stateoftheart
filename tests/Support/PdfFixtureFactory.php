<?php

namespace Tests\Support;

/**
 * Synthetic PDFs owned by this project; no downloaded papers or user data.
 * Offsets, stream lengths and (for one sample) Standard Security R2 encryption
 * are generated from bytes instead of checking binary fixtures into Git.
 */
final class PdfFixtureFactory
{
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
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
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
