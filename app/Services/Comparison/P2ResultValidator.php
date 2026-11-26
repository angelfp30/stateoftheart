<?php

namespace App\Services\Comparison;

use JsonException;

final class P2ResultValidator
{
    /** @param list<array<string, mixed>> $documents Internally obtained P1 inputs.
     * @return array<string, mixed>
     */
    public function evaluate(string $json, array $documents): array
    {
        try {
            $rows = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $this->invalid('invalid_json');
        }
        if (! is_array($rows) || ! array_is_list($rows) || ! str_starts_with(ltrim($json), '[')) {
            return $this->invalid('invalid_list');
        }
        $seen = [];
        foreach ($rows as $row) {
            if (! $this->validRow($row)) {
                return $this->invalid('invalid_row_schema');
            }
            $docs = $row['related_document_refs'];
            sort($docs);
            $key = json_encode([$row['type'], $this->normalize($row['description']), $docs], JSON_THROW_ON_ERROR);
            if (isset($seen[$key])) {
                return $this->invalid('duplicate_finding');
            }
            $seen[$key] = true;
        }
        $facts = [];
        $sources = [];
        $known = [];
        foreach ($documents as $document) {
            $known[] = $document['document_ref'];
            foreach ($document['facts'] as $fact) {
                $facts[$fact['id']] = $fact;
            }
            foreach ($document['evidence'] as $item) {
                $sources[$item['id']] = $item;
            }
        }
        $findings = [];
        foreach ($rows as $row) {
            $reason = $this->assess($row, $known, $facts, $sources);
            $findings[] = ['proposal' => $row, 'assessment' => $reason === null ? 'traceable' : 'needs_review',
                'reason' => $reason ?? 'documentary_links_checked',
                'candidate_for_p3' => $reason === null, 'relation_confirmed' => false,
                'scientific_verification' => 'not_performed', 'semantic_review' => 'required'];
        }

        return ['schema_valid' => true, 'error' => null, 'findings' => $findings,
            'candidate_count' => count(array_filter($findings, fn ($finding) => $finding['candidate_for_p3'])),
            'status' => $rows === [] ? 'no_findings' : 'needs_semantic_review'];
    }

    /** @return array<string, mixed> */
    public function invalid(string $reason): array
    {
        return ['schema_valid' => false, 'error' => $reason, 'findings' => [],
            'candidate_count' => 0, 'status' => 'needs_review'];
    }

    private function validRow(mixed $row): bool
    {
        $keys = ['type', 'description', 'justification', 'related_document_refs', 'evidence_refs', 'gap_origin', 'gap_category', 'uncertainty_note', 'comparison'];
        if (! $this->keys($row, $keys) || ! in_array($row['type'], P2Prompt::TYPES, true)
            || ! $this->text($row['description'], 6000) || ! $this->text($row['justification'], 12000)
            || ! $this->refs($row['related_document_refs']) || ! $this->refs($row['evidence_refs'])
            || ($row['uncertainty_note'] !== null && ! $this->text($row['uncertainty_note'], 2000))
            || ! $this->keys($row['comparison'], ['status', 'basis'])
            || ! in_array($row['comparison']['status'], ['comparable', 'complementary', 'not_comparable', 'undetermined'], true)
            || ! is_array($row['comparison']['basis']) || ! array_is_list($row['comparison']['basis'])) {
            return false;
        }
        if ($row['type'] === 'research_gap') {
            if (! in_array($row['gap_origin'], ['declared', 'inferred'], true)
                || ! in_array($row['gap_category'], P2Prompt::CATEGORIES, true)) {
                return false;
            }
        } elseif ($row['gap_origin'] !== null || $row['gap_category'] !== null) {
            return false;
        }
        foreach ($row['comparison']['basis'] as $basis) {
            if (! $this->keys($basis, ['fact_ref', 'quote']) || ! $this->text($basis['fact_ref'], 127) || ! $this->text($basis['quote'], 12000)) {
                return false;
            }
        }

        return true;
    }

    /** @param list<string> $keys */
    private function keys(mixed $value, array $keys): bool
    {
        return is_array($value) && count($value) === count($keys) && array_diff(array_keys($value), $keys) === [];
    }

    private function text(mixed $value, int $max): bool
    {
        return is_string($value) && mb_check_encoding($value, 'UTF-8') && trim($value) !== '' && mb_strlen($value) <= $max;
    }

    private function refs(mixed $value): bool
    {
        if (! is_array($value) || ! array_is_list($value)) {
            return false;
        }
        foreach ($value as $ref) {
            if (! $this->text($ref, 127)) {
                return false;
            }
        }

        return count(array_unique($value)) === count($value);
    }

    /** @param array<string, mixed> $row
     * @param  list<string>  $known
     * @param  array<string, array<string, mixed>>  $facts
     * @param  array<string, array<string, mixed>>  $sources
     */
    private function assess(array $row, array $known, array $facts, array $sources): ?string
    {
        $docs = $row['related_document_refs'];
        if (array_diff($docs, $known) !== []) {
            return 'foreign_document';
        }
        $declared = $row['type'] === 'research_gap' && $row['gap_origin'] === 'declared';
        if (count($docs) < ($declared ? 1 : 2)) {
            return 'insufficient_documents';
        }
        if ($row['comparison']['basis'] === [] || $row['evidence_refs'] === []) {
            return 'no_documentary_support';
        }
        $fields = [];
        $refs = [];
        $quotes = [];
        $used = [];
        foreach ($row['comparison']['basis'] as $basis) {
            $fact = $facts[$basis['fact_ref']] ?? null;
            if ($fact === null || ($fact['assessment'] ?? null) !== 'supported'
                || ($fact['accepted_availability'] ?? null) !== 'present'
                || ! is_string($fact['accepted_value'] ?? null)
                || ! in_array($fact['proposal']['document_ref'], $docs, true)) {
                return 'invalid_p1_fact';
            }
            if (isset($used[$basis['fact_ref']])) {
                return 'duplicate_basis';
            }
            $used[$basis['fact_ref']] = true;
            if (! $this->literal($fact['accepted_value'], $basis['quote'])) {
                return 'quote_not_in_p1_value';
            }
            $doc = $fact['proposal']['document_ref'];
            $fields[$doc][] = $fact['field_code'];
            $quotes[] = $basis['quote'];
            foreach ($fact['evidence_refs'] as $ref) {
                $source = $sources[$ref] ?? null;
                if ($source === null || ($source['status'] ?? null) !== 'attributable'
                    || $source['document_id'] !== $fact['document_id']
                    || $source['run_document_id'] !== $fact['run_document_id']
                    || ! $this->literal($source['fragment'], $basis['quote'])) {
                    return 'invalid_documentary_link';
                }
                $refs[] = $ref;
            }
        }
        if (array_diff($docs, array_keys($fields)) !== []) {
            return 'uncovered_document';
        }
        if (array_diff($refs, $row['evidence_refs']) !== [] || array_diff($row['evidence_refs'], $refs) !== []) {
            return 'evidence_basis_mismatch';
        }
        if (($row['comparison']['status'] === 'undetermined' || ($row['type'] === 'research_gap' && ! $declared))
            && $row['uncertainty_note'] === null) {
            return 'uncertainty_required';
        }
        if ($declared) {
            foreach ($fields as $codes) {
                if (! in_array('C09', $codes, true)) {
                    return 'declared_gap_requires_c09';
                }
            }
        } elseif ($row['type'] === 'research_gap') {
            foreach ($fields as $codes) {
                if (! in_array('C07', $codes, true) || count(array_intersect($codes, ['C02', 'C03', 'C04', 'C05', 'C06'])) === 0) {
                    return 'inferred_gap_requires_cross_evidence';
                }
            }
        }
        $opposition = $row['type'] === 'contradiction' || $row['gap_category'] === 'contradictory_evidence';
        if ($opposition) {
            if ($row['comparison']['status'] !== 'comparable') {
                return 'contradiction_requires_comparability';
            }
            foreach ($fields as $codes) {
                if (array_diff(['C02', 'C03', 'C04', 'C05', 'C06', 'C07'], $codes) !== []) {
                    return 'contradiction_requires_comparison_dimensions';
                }
            }

            // Even complete documentary links cannot establish semantic opposition automatically.
            return 'opposition_requires_semantic_review';
        }
        if (in_array($row['type'], ['similarity', 'difference', 'trend'], true)) {
            foreach ($fields as $codes) {
                if (count(array_intersect($codes, ['C02', 'C03', 'C04', 'C05', 'C06', 'C07'])) === 0) {
                    return 'comparison_requires_relevant_fields';
                }
            }
        }
        if ($row['type'] === 'trend') {
            if ($row['comparison']['status'] !== 'comparable') {
                return 'trend_requires_comparability';
            }
            foreach ($fields as $codes) {
                if (array_diff(['C03', 'C06', 'C07'], $codes) !== []) {
                    return 'trend_requires_results_and_limits';
                }
            }
        }
        // Numeric claims must occur with their sign/decimal boundaries in the cited P1 quotations.
        // This is not a semantic check of units, causality or arbitrary paraphrases.
        preg_match_all('/(?<![\pL\pN_\-])[-+]?\d+(?:[.,]\d+)*(?:\s*%)?(?![\pL\pN_\-])/u', $row['description'].' '.$row['justification'], $numbers);
        foreach ($numbers[0] as $number) {
            if (! $this->literal(implode(' ', $quotes), $number)) {
                return 'unsupported_number';
            }
        }

        return null;
    }

    private function literal(string $source, string $value): bool
    {
        return preg_match('/(?<![\pL\pN.,+\-])'.preg_quote($this->normalize($value), '/').'(?![\pL\pN.,])/u', $this->normalize($source)) === 1;
    }

    private function normalize(string $value): string
    {
        return trim(preg_replace('/[\s\p{Z}\x{FEFF}]+/u', ' ', $value) ?? '');
    }
}
