<?php

namespace App\Services\Documents;

use Smalot\PdfParser\RawData\FilterHelper;
use Throwable;

/** Classify, never repair or suppress, the locked Smalot ASCII85-z defect. */
final class PdfCompatibilityFilters extends FilterHelper
{
    public bool $knownFlateProbe = false;

    private ?string $knownAscii85 = null;

    public function decodeFilter(string $filter, string $data, int $decodeMemoryLimit = 0): string
    {
        $this->knownFlateProbe = $filter === 'FlateDecode' && $this->knownAscii85 === hash('sha256', $data);
        try {
            return parent::decodeFilter($filter, $data, $decodeMemoryLimit);
        } catch (Throwable $exception) {
            if ($filter === 'ASCII85Decode' && $exception->getMessage() === 'decodeFilterASCII85Decode: invalid code'
                && $this->validZlibAscii85($data, min($decodeMemoryLimit, 16777216))) {
                $this->knownAscii85 = hash('sha256', $data);
            }
            throw $exception;
        } finally {
            $this->knownFlateProbe = false;
        }
    }

    private function validZlibAscii85(string $data, int $limit): bool
    {
        if ($limit < 1 || strlen($data) > intdiv($limit, 5) || ! str_contains($data, 'z')) {
            return false;
        }
        $data = (string) preg_replace('/[\x00\x09\x0a\x0c\x0d\x20]/', '', $data);
        if (str_starts_with($data, '<~')) {
            $data = substr($data, 2);
        }
        if (! str_ends_with($data, '~>')) {
            return false;
        }
        $data = substr($data, 0, -2);
        $group = 0;
        $tuple = 0;
        for ($i = 0, $length = strlen($data); $i < $length; $i++) {
            if ($data[$i] === 'z') {
                if ($group !== 0) {
                    return false;
                }

                continue;
            }
            $value = ord($data[$i]) - 33;
            if ($value < 0 || $value > 84) {
                return false;
            }
            $tuple = $tuple * 85 + $value;
            if (++$group === 5) {
                if ($tuple > 0xFFFFFFFF) {
                    return false;
                }
                $group = $tuple = 0;
            }
        }
        if ($group === 1) {
            return false;
        }
        if ($group > 1) {
            while ($group++ < 5) {
                $tuple = $tuple * 85 + 84;
            }
            if ($tuple > 0xFFFFFFFF) {
                return false;
            }
        }
        try {
            // Expanding a valid zero tuple is byte-exact, only for independent classification.
            $decoded = parent::decodeFilter('ASCII85Decode', str_replace('z', '!!!!!', $data).'~>', $limit);
            $inflated = @gzuncompress($decoded, $limit);

            return $inflated !== false && $inflated !== '';
        } catch (Throwable) {
            return false;
        }
    }
}
