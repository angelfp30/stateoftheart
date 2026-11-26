<?php

namespace App\Services\Utilization;

use JsonException;

/** Referential checks only. Literal localization never proves semantic utilization. */
final class P5ResultValidator
{
    /** @param array<string, mixed> $p4 Internally retained P4, never external authority.
     * @return array<string, mixed>
     */
    public function project(array $p4): array
    {
        $p3 = $p4['p3_result'];
        $factDecisions = array_column($p3['selection_snapshot']['fact_decisions'], null, 'fact_ref');
        $findingDecisions = array_column($p3['selection_snapshot']['finding_decisions'], null, 'finding_ref');
        $sources = [];
        $evidence = [];
        $documents = [];
        foreach ($p3['p2_result']['p1_results'] as $document) {
            $documents[] = $document['document_ref'];
            $evidence = [...$evidence, ...$document['evidence']];
            foreach ($document['facts'] as $fact) {
                $sources[] = ['source_type' => 'fact', 'source_ref' => $fact['id'],
                    'selected' => $factDecisions[$fact['id']]['selected'], 'selection_decision' => $factDecisions[$fact['id']],
                    'protected' => false, 'source' => $fact];
            }
        }
        foreach ($p3['p2_result']['findings'] as $finding) {
            $sources[] = ['source_type' => 'finding', 'source_ref' => $finding['id'],
                'selected' => $findingDecisions[$finding['id']]['selected'],
                'selection_decision' => $findingDecisions[$finding['id']],
                'protected' => in_array($finding['id'], $p3['protected_finding_refs'], true), 'source' => $finding];
        }

        $known = ['source_fact_refs' => [], 'related_finding_refs' => [], 'context_refs' => [],
            'citation_refs' => array_column($evidence, 'id'), 'related_document_refs' => $documents];
        $selected = [];
        foreach ($sources as $source) {
            $field = $source['source_type'] === 'fact' ? 'source_fact_refs' : 'related_finding_refs';
            $known[$field][] = $source['source_ref'];
            $selected[$source['source_ref']] = $source['selected'];
        }
        $known['context_refs'] = $known['related_finding_refs'];
        $issues = [];
        foreach ($p4['writing_blocks'] as $block) {
            foreach ($known as $field => $refs) {
                foreach ($block[$field] as $ref) {
                    $code = ! in_array($ref, $refs, true) ? 'unknown_writing_reference'
                        : (isset($selected[$ref]) && ! $selected[$ref] ? 'unselected_writing_reference' : null);
                    if ($code !== null) {
                        $issues[] = ['code' => $code, 'field' => $field, 'reference' => $ref, 'block_ref' => $block['id']];
                    }
                }
            }
        }

        return ['sources' => $sources, 'evidence' => $evidence, 'writing_reference_issues' => $issues, 'writing_blocks' => $p4['writing_blocks'],
            'protected_context' => $p4['writing_scope']['protected_context'],
            'p3_result_ref' => $p3['id'], 'selection_sha256' => $p3['selection_sha256'],
            'p4_result_ref' => $p4['id'], 'blocks_sha256' => $p4['blocks_sha256']];
    }

    /** @param array<string, mixed> $scope
     * @return array<string, mixed>
     */
    public function evaluate(string $json, array $scope): array
    {
        try {
            $objects = json_decode($json, false, 64, JSON_THROW_ON_ERROR);
            $rows = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $this->invalid('invalid_json');
        }
        if (! is_array($objects) || ! is_array($rows) || ! array_is_list($rows)) {
            return $this->invalid('invalid_match_list');
        }
        $sources = [];
        foreach ($scope['sources'] as $source) {
            $sources[$source['source_type'].':'.$source['source_ref']] = $source;
        }
        $blocks = array_column($scope['writing_blocks'], null, 'id');
        $seen = [];
        $statuses = [];
        $matches = [];
        $warnings = $scope['writing_reference_issues'] ?? [];
        foreach ($rows as $index => $row) {
            if (! $this->validRow($row, $objects[$index])) {
                return $this->invalid('invalid_match_schema');
            }
            $key = $row['source_type'].':'.$row['source_ref'];
            if (! isset($sources[$key])) {
                return $this->invalid('unknown_or_mistyped_source', $rows);
            }
            $block = $row['block_ref'] === null ? null : ($blocks[$row['block_ref']] ?? null);
            if ($row['block_ref'] !== null && $block === null) {
                return $this->invalid('unknown_block', $rows);
            }
            if (($row['matched_text'] === null) !== ($row['block_ref'] === null)
                || ($row['usage_status'] === 'used' && $block === null)
                || ($row['usage_status'] === 'not_used' && $block !== null)
                || ($row['usage_status'] !== 'used' && $row['explanation'] === null)) {
                return $this->invalid('inconsistent_usage_location', $rows);
            }
            if ($block !== null && ($block['block_type'] !== 'paragraph'
                || ! str_contains($this->normalize($block['content']), $this->normalize($row['matched_text'])))) {
                return $this->invalid('unlocatable_match', $rows);
            }
            $signature = json_encode([$key, $row['usage_status'], $row['block_ref'],
                $row['matched_text'] === null ? null : $this->normalize($row['matched_text'])], JSON_THROW_ON_ERROR);
            if (isset($seen[$signature])) {
                return $this->invalid('duplicate_match', $rows);
            }
            $seen[$signature] = true;
            $statuses[$key][] = $row['usage_status'];
            $source = $sources[$key];
            if ($row['usage_status'] !== 'not_used' && ! $source['selected']) {
                $warnings[] = ['code' => 'unselected_usage_proposed', 'source_type' => $row['source_type'],
                    'source_ref' => $row['source_ref'], 'block_ref' => $row['block_ref']];
            }
            $matches[] = [...$row, 'selected' => $source['selected'], 'protected' => $source['protected'],
                'localization_verified' => $block !== null, 'semantic_review' => 'required'];
        }
        if (array_diff(array_keys($sources), array_keys($statuses)) !== []) {
            return $this->invalid('missing_source_decisions', $rows);
        }
        $sourceUsage = [];
        foreach ($sources as $key => $source) {
            $states = $statuses[$key];
            if (in_array('not_used', $states, true) && count($states) !== 1) {
                return $this->invalid('conflicting_source_decisions', $rows);
            }
            // Mixed or unresolved use stays ambiguous; it is never promoted to full coverage.
            $status = in_array('ambiguous', $states, true) ? 'ambiguous' : $states[0];
            $sourceUsage[] = ['source_type' => $source['source_type'], 'source_ref' => $source['source_ref'],
                'selected' => $source['selected'], 'protected' => $source['protected'], 'usage_status' => $status];
            if ($status === 'not_used' && ($source['selected'] || $source['protected'])) {
                $warnings[] = ['code' => $source['protected'] ? 'protected_source_not_used' : 'selected_source_not_used',
                    'source_type' => $source['source_type'], 'source_ref' => $source['source_ref'], 'block_ref' => null];
            }
        }

        return ['schema_valid' => true, 'technical_valid' => true, 'error' => null, 'proposal' => $rows,
            'usage_matches' => $matches, 'source_usage' => $sourceUsage, 'warnings' => $warnings,
            'status' => 'usage_proposed_needs_semantic_review', 'semantic_review' => 'required',
            'scientific_verification' => 'not_performed', 'scientifically_approved' => false,
            'semantic_checks_pending' => ['source_to_text_entailment', 'partial_usage_and_omissions',
                'unidentified_support', 'protected_opposition_limits_and_uncertainty']];
    }

    /** @param list<array<string, mixed>>|null $proposal
     * @return array<string, mixed>
     */
    public function invalid(string $reason, ?array $proposal = null): array
    {
        return ['schema_valid' => $proposal !== null, 'technical_valid' => false, 'error' => $reason,
            'proposal' => $proposal, 'usage_matches' => [], 'source_usage' => [], 'warnings' => [],
            'status' => 'needs_review', 'semantic_review' => 'required', 'scientific_verification' => 'not_performed',
            'scientifically_approved' => false, 'semantic_checks_pending' => []];
    }

    private function validRow(mixed $row, mixed $object): bool
    {
        $keys = ['source_type', 'source_ref', 'usage_status', 'block_ref', 'matched_text', 'explanation'];
        if (! $object instanceof \stdClass || ! is_array($row) || count($row) !== count($keys)
            || array_diff(array_keys($row), $keys) !== []
            || ! in_array($row['source_type'], ['fact', 'finding'], true)
            || ! in_array($row['usage_status'], ['used', 'not_used', 'ambiguous'], true)
            || ! $this->text($row['source_ref'])) {
            return false;
        }
        foreach (['block_ref', 'matched_text', 'explanation'] as $key) {
            if ($row[$key] !== null && ! $this->text($row[$key])) {
                return false;
            }
        }

        return true;
    }

    private function text(mixed $value): bool
    {
        return is_string($value) && mb_check_encoding($value, 'UTF-8') && $this->normalize($value) !== '';
    }

    private function normalize(string $value): string
    {
        // Only whitespace. Do not erase negation, punctuation, case, numbers, signs or accents.
        return trim(preg_replace('/[\s\p{Z}\x{FEFF}]+/u', ' ', $value) ?? '');
    }
}
