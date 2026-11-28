<?php

namespace App\Support;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Five optional user-provided fields; no scientific extraction or verification. */
final class BibliographicMetadata
{
    public const NOTICE = 'Metadatos proporcionados por el usuario, sin verificación automática. Catálogo básico; no constituye una bibliografía APA 7.';

    /** @return array{title: ?string, authors: list<string>, year: ?int, journal: ?string, doi: ?string}|null */
    public static function validate(mixed $value): ?array
    {
        if ($value === null) {
            return null;
        }
        if (! is_array($value) || array_is_list($value)
            || array_diff(array_keys($value), ['title', 'authors', 'year', 'journal', 'doi']) !== []) {
            throw ValidationException::withMessages(['bibliographic_metadata' => 'La estructura bibliográfica no es válida.']);
        }
        $text = static function (string $attribute, mixed $text, \Closure $fail): void {
            if (! is_string($text) || trim($text) === '' || ! mb_check_encoding($text, 'UTF-8')
                || preg_match('/[\x00-\x1F\x7F\x{FFFE}\x{FFFF}]/u', $text)) {
                $fail('Introduce texto válido y no vacío.');
            }
        };
        Validator::make(['bibliographic_metadata' => $value], [
            'bibliographic_metadata.title' => ['sometimes', 'nullable', 'string', 'max:500', $text],
            'bibliographic_metadata.authors' => ['sometimes', 'array', 'list', 'max:100'],
            'bibliographic_metadata.authors.*' => ['required', 'string', 'max:300', $text],
            'bibliographic_metadata.year' => ['sometimes', 'nullable', function (string $attribute, mixed $year, \Closure $fail): void {
                if (! is_int($year) || $year < 1 || $year > 9999) {
                    $fail('El año debe ser un entero entre 1 y 9999.');
                }
            }],
            'bibliographic_metadata.journal' => ['sometimes', 'nullable', 'string', 'max:300', $text],
            'bibliographic_metadata.doi' => ['sometimes', 'nullable', 'string', 'max:500', 'regex:~^(?:https://doi\.org/)?10\.\d{4,9}/[^\s<>]+$~i', $text],
        ])->validate();
        $result = ['title' => $value['title'] ?? null, 'authors' => $value['authors'] ?? [],
            'year' => $value['year'] ?? null, 'journal' => $value['journal'] ?? null, 'doi' => $value['doi'] ?? null];

        return $result['title'] === null && $result['authors'] === [] && $result['year'] === null
            && $result['journal'] === null && $result['doi'] === null ? null : $result;
    }

    /** @param array<string, mixed> $reference */
    public static function reference(array $reference, bool $includeLabel = true): string
    {
        $metadata = self::validate($reference['bibliographic_metadata'] ?? null);
        $label = $includeLabel ? '['.$reference['label'].'] ' : '';
        if ($metadata === null) {
            return $label.$reference['original_name'];
        }
        $parts = array_filter([
            $metadata['authors'] === [] ? null : implode('; ', $metadata['authors']),
            $metadata['year'] === null ? null : (string) $metadata['year'],
            $metadata['title'] ?? $reference['original_name'],
            $metadata['journal'], $metadata['doi'],
        ], fn ($part) => $part !== null);

        return $label.implode(' · ', $parts);
    }
}
