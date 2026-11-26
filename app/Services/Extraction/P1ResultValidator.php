<?php

namespace App\Services\Extraction;

use JsonException;

final class P1ResultValidator
{
    /** @param list<array<string, mixed>> $evidence Trusted observations from the current F2.4 call.
     * @return array<string, mixed>
     */
    public function evaluate(string $json, string $documentRef, array $evidence): array
    {
        try {
            $rows = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $this->invalid('invalid_json');
        }
        if (! is_array($rows) || ! array_is_list($rows) || ! str_starts_with(ltrim($json), '[') || count($rows) > 90) {
            return $this->invalid('invalid_list');
        }
        $seen = [];
        foreach ($rows as $row) {
            if (! $this->validRow($row)) {
                return $this->invalid('invalid_row_schema');
            }
            $key = json_encode($row, JSON_THROW_ON_ERROR);
            if (isset($seen[$key])) {
                return $this->invalid('duplicate_row');
            }
            $seen[$key] = true;
        }
        $indexed = [];
        foreach ($evidence as $item) {
            $indexed[$item['id']] = $item;
        }
        $facts = [];
        $fields = [];
        foreach ($rows as $row) {
            $assessment = $this->assess($row, $documentRef, $indexed);
            $facts[] = ['proposal' => $row, ...$assessment,
                // Only supported proposals can be consumed by later stages.
                'accepted_value' => $assessment['assessment'] === 'supported' ? $row['value'] : null,
                'accepted_availability' => $assessment['assessment'] === 'supported' ? $row['availability'] : null,
                'origin' => 'gemini_p1_simulated', 'scientific_verification' => 'not_performed'];
            $fields[$row['field_code']][] = $assessment['assessment'];
        }
        $coverage = [];
        foreach (P1Prompt::FIELDS as $code => $label) {
            $states = $fields[$code] ?? [];
            $coverage[$code] = ['assessment' => $states === [] ? 'insufficient'
                : (in_array('unverifiable', $states, true) ? 'unverifiable'
                    : (in_array('insufficient', $states, true) ? 'insufficient' : 'supported')),
                'reason' => $states === [] ? 'missing_field' : 'see_fact_assessments'];
        }
        $supported = count(array_filter($facts, fn ($fact) => $fact['assessment'] === 'supported'));

        return ['schema_valid' => true, 'error' => null, 'facts' => $facts, 'fields' => $coverage,
            'supported_count' => $supported, 'status' => count(array_filter($coverage, fn ($field) => $field['assessment'] !== 'supported')) === 0 ? 'supported' : 'needs_review'];
    }

    private function validRow(mixed $row): bool
    {
        $keys = ['document_ref', 'field_code', 'value', 'availability', 'evidence_refs', 'uncertainty_note'];
        if (! is_array($row) || count($row) !== count($keys) || array_diff(array_keys($row), $keys) !== []
            || ! $this->text($row['document_ref'], 127) || ! is_string($row['field_code'])
            || ! array_key_exists($row['field_code'], P1Prompt::FIELDS)
            || ! in_array($row['availability'], ['present', 'not_declared', 'not_applicable'], true)
            || ! is_array($row['evidence_refs']) || ! array_is_list($row['evidence_refs']) || count($row['evidence_refs']) > 20
            || ($row['uncertainty_note'] !== null && ! $this->text($row['uncertainty_note'], 2000))) {
            return false;
        }
        if ($row['availability'] === 'present' ? ! $this->text($row['value'], 12000) : $row['value'] !== null) {
            return false;
        }
        foreach ($row['evidence_refs'] as $ref) {
            if (! $this->text($ref, 127)) {
                return false;
            }
        }

        return count(array_unique($row['evidence_refs'])) === count($row['evidence_refs']);
    }

    private function text(mixed $value, int $max): bool
    {
        return is_string($value) && mb_check_encoding($value, 'UTF-8') && trim($value) !== '' && mb_strlen($value) <= $max;
    }

    /** @param array<string, mixed> $row
     * @param  array<string, array<string, mixed>>  $indexed
     * @return array{assessment: string, reason: string}
     */
    private function assess(array $row, string $documentRef, array $indexed): array
    {
        if ($row['document_ref'] !== $documentRef) {
            return ['assessment' => 'unverifiable', 'reason' => 'foreign_document'];
        }
        if ($row['evidence_refs'] === []) {
            return ['assessment' => 'insufficient', 'reason' => 'no_documentary_support'];
        }
        $sources = [];
        foreach ($row['evidence_refs'] as $ref) {
            $item = $indexed[$ref] ?? null;
            if ($item === null || ($item['status'] ?? null) !== 'attributable' || ! is_string($item['fragment'] ?? null)) {
                return ['assessment' => 'unverifiable', 'reason' => 'invalid_evidence_reference'];
            }
            $sources[] = $this->normalize($item['fragment']);
        }
        if ($row['availability'] !== 'present') {
            // Absence is supported only by an explicit scoped declaration, never by retrieval silence.
            $supported = count(array_filter($sources, fn ($source) => $this->negativeDeclaration($source, $row['field_code'], $row['availability']))) === count($sources);

            return ['assessment' => $supported ? 'supported' : 'insufficient',
                'reason' => $supported ? 'explicit_'.$row['availability'] : 'absence_not_established'];
        }
        $value = $this->normalize($row['value']);
        foreach ($sources as $source) {
            if (! $this->literal($source, $value)) {
                return ['assessment' => 'unverifiable', 'reason' => 'value_not_in_cited_fragment'];
            }
        }
        // Conservative scope checks, not an automatic semantic/scientific certification.
        $scope = match ($row['field_code']) {
            'C01' => '/\A(?:Contexto|País del estudio|Study context|Study country)\s*:/iu',
            'C08' => '/\A(?:Trabajo(?:s)? futuro(?:s)?(?: declarado(?:s)?)?|Future work)\b(?![^:]*:\s*(?:no\b|not\b))/iu',
            'C09' => '/\A(?:Brecha(?: de investigación)? declarada|Declared (?:research )?gap)\b/iu',
            default => null,
        };
        if ($scope !== null && preg_match($scope, $value) !== 1) {
            return ['assessment' => 'unverifiable', 'reason' => 'explicit_field_scope_required'];
        }

        return ['assessment' => 'supported', 'reason' => 'literal_documentary_support'];
    }

    private function negativeDeclaration(string $source, string $field, string $availability): bool
    {
        $subject = match ($field) {
            'C01' => 'contexto(?: del estudio)?|study context', 'C02' => 'objetivo|objective',
            'C03' => 'metodología|método|methodology', 'C04' => 'población|population',
            'C05' => 'muestra|sample', 'C06' => 'resultado[s]?|results', 'C07' => 'limitaciones|limitations',
            'C08' => 'trabajo[s]? futuro[s]?|agenda|future work', 'C09' => 'brecha[s]?|research gap[s]?',
            default => '(?!)',
        };
        if ($availability === 'not_applicable') {
            return preg_match('/(?:'.$subject.')\s*:\s*(?:no aplica|not applicable)\b/iu', $source) === 1;
        }

        return preg_match('/(?:no se (?:declara[n]?|formula[n]?|reporta[n]?|propone[n]?)|no declara)[^.!?\n]{0,70}(?:'.$subject.')\b/iu', $source) === 1
            || preg_match('/(?:'.$subject.')\s*:\s*(?:no se (?:declara|propone|reporta)|no declarado|not (?:declared|reported))\b/iu', $source) === 1;
    }

    private function literal(string $source, string $value): bool
    {
        $left = preg_match('/\A[\pN+\-]/u', $value) === 1 ? '[\pL\pN.,+\-]' : '[\pL\pN]';
        $right = preg_match('/\pN\z/u', $value) === 1 ? '[\pL\pN.,]' : '[\pL\pN]';

        return preg_match('/(?<!'.$left.')'.preg_quote($value, '/').'(?!'.$right.')/u', $source) === 1;
    }

    private function normalize(string $text): string
    {
        return trim(preg_replace('/[\s\p{Z}\x{FEFF}]+/u', ' ', $text) ?? '');
    }

    /** @return array<string, mixed> */
    public function invalid(string $reason, string $assessment = 'unverifiable'): array
    {
        return ['schema_valid' => false, 'error' => $reason, 'status' => 'needs_review', 'supported_count' => 0,
            'facts' => [], 'fields' => array_fill_keys(array_keys(P1Prompt::FIELDS), ['assessment' => $assessment, 'reason' => $reason])];
    }
}
