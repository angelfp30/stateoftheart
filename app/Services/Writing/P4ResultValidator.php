<?php

namespace App\Services\Writing;

use JsonException;

final class P4ResultValidator
{
    /** Project internally retained P3 into the exact writing scope. No external authority is authenticated here.
     * @param  array<string, mixed>  $p3
     * @return array<string, mixed>
     */
    public function project(array $p3): array
    {
        $p2 = $p3['p2_result'];
        $originalFacts = [];
        $originalEvidence = [];
        $documents = [];
        foreach ($p2['p1_results'] as $index => $document) {
            $documents[] = ['document_ref' => $document['document_ref'], 'label' => 'D'.($index + 1)];
            foreach ($document['facts'] as $fact) {
                $originalFacts[$fact['id']] = $fact;
            }
            foreach ($document['evidence'] as $item) {
                $originalEvidence[$item['id']] = $item;
            }
        }
        $allFindings = array_column($p2['findings'], null, 'id');
        $facts = [];
        $findings = [];
        $axes = [];
        $planned = [];
        foreach ($p3['planned_axes'] as $axis) {
            $factRefs = $axis['fact_refs'];
            foreach ($axis['finding_refs'] as $ref) {
                $findings[$ref] = ['id' => $ref, ...$allFindings[$ref]['proposal'],
                    'scientific_verification' => 'not_performed'];
                $factRefs = [...$factRefs, ...array_column($allFindings[$ref]['proposal']['comparison']['basis'], 'fact_ref')];
            }
            $factRefs = array_values(array_unique($factRefs));
            foreach ($factRefs as $ref) {
                $facts[$ref] = $this->fact($originalFacts[$ref]);
            }
            $planned = [...$planned, ...$axis['evidence_refs']];
            $axes[] = ['id' => $axis['id'], 'title' => $axis['title'], 'purpose' => $axis['purpose'],
                'fact_refs' => $factRefs, 'finding_refs' => $axis['finding_refs'],
                'evidence_refs' => $axis['evidence_refs'], 'uncertainty_note' => $axis['uncertainty_note']];
        }
        $planned = array_values(array_unique($planned));
        $citations = [];
        foreach ($planned as $ref) {
            $item = $originalEvidence[$ref];
            $citations[] = ['id' => $ref, 'document_ref' => 'document:'.$item['document_id']];
        }
        $represented = array_unique(array_column($facts, 'document_ref'));
        $context = [];
        foreach ($p3['protected_finding_refs'] as $ref) {
            $finding = $allFindings[$ref];
            $proposal = $finding['proposal'];
            $usable = $finding['candidate_for_p3'] || $finding['reason'] === 'opposition_requires_semantic_review';
            $contextFacts = [];
            if ($usable) {
                foreach ($proposal['comparison']['basis'] as $basis) {
                    $fact = $originalFacts[$basis['fact_ref']] ?? null;
                    if ($fact !== null && $fact['assessment'] === 'supported' && $fact['accepted_availability'] === 'present'
                        && array_diff($fact['evidence_refs'], $planned) === []) {
                        $contextFacts[$fact['id']] = $this->fact($fact);
                    }
                }
            }
            $opposition = $proposal['type'] === 'contradiction' || $proposal['gap_category'] === 'contradictory_evidence';
            $context[] = ['id' => $ref, 'type' => $proposal['type'], 'comparison_status' => $proposal['comparison']['status'],
                'reason' => $finding['reason'], 'uncertainty_note' => $proposal['uncertainty_note'],
                'mandatory' => $opposition && array_intersect($proposal['related_document_refs'], $represented) !== [],
                'facts' => array_values($contextFacts), 'selected_as_finding' => isset($findings[$ref]),
                'scientific_verification' => 'not_performed'];
        }

        return ['axes' => $axes, 'documents' => $documents, 'facts' => array_values($facts),
            'findings' => array_values($findings), 'citations' => $citations, 'protected_context' => $context];
    }

    /** @param array<string, mixed> $fact
     * @return array<string, mixed>
     */
    private function fact(array $fact): array
    {
        return ['id' => $fact['id'], 'document_ref' => $fact['proposal']['document_ref'],
            'field_code' => $fact['field_code'], 'value' => $fact['accepted_value'], 'evidence_refs' => $fact['evidence_refs']];
    }

    /** @param array<string, mixed> $scope Trusted projection from the frozen P3 session.
     * @return array<string, mixed>
     */
    public function evaluate(string $json, array $scope): array
    {
        try {
            $objects = json_decode($json, false, 64, JSON_THROW_ON_ERROR);
            $blocks = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $this->invalid('invalid_json');
        }
        if (! is_array($objects) || ! is_array($blocks) || ! array_is_list($blocks) || $blocks === []) {
            return $this->invalid('invalid_block_list');
        }
        foreach ($blocks as $index => $block) {
            if (! $this->validBlock($block, $objects[$index])) {
                return $this->invalid('invalid_block_schema');
            }
            if ($block['position'] !== $index + 1) {
                return $this->invalid('invalid_block_order', $blocks);
            }
        }
        $facts = array_column($scope['facts'], null, 'id');
        $findings = array_column($scope['findings'], null, 'id');
        $axes = array_column($scope['axes'], null, 'id');
        $contexts = array_column($scope['protected_context'], null, 'id');
        $labels = array_column($scope['documents'], 'label', 'document_ref');
        $seenText = [];
        $representedContexts = [];
        $integrated = false;
        foreach ($blocks as $block) {
            $axisFacts = [];
            $axisFindings = [];
            $axisCitations = [];
            if ($block['axis_refs'] === [] || array_diff($block['axis_refs'], array_keys($axes)) !== []) {
                return $this->invalid('foreign_or_missing_axis', $blocks);
            }
            foreach ($block['axis_refs'] as $ref) {
                $axisFacts = [...$axisFacts, ...$axes[$ref]['fact_refs']];
                $axisFindings = [...$axisFindings, ...$axes[$ref]['finding_refs']];
                $axisCitations = [...$axisCitations, ...$axes[$ref]['evidence_refs']];
            }
            if (array_diff($block['source_fact_refs'], $axisFacts) !== []
                || array_diff($block['related_finding_refs'], $axisFindings) !== []
                || array_diff($block['citation_refs'], $axisCitations) !== []
                || array_diff($block['context_refs'], array_keys($contexts)) !== []) {
                return $this->invalid('excluded_or_foreign_source', $blocks);
            }
            $refs = [];
            $docs = [];
            $values = [];
            foreach ($block['source_fact_refs'] as $ref) {
                $fact = $facts[$ref];
                $refs = [...$refs, ...$fact['evidence_refs']];
                $docs[] = $fact['document_ref'];
                $values[] = $fact['value'];
            }
            foreach ($block['related_finding_refs'] as $ref) {
                $finding = $findings[$ref];
                $refs = [...$refs, ...$finding['evidence_refs']];
                $docs = [...$docs, ...$finding['related_document_refs']];
                foreach ($finding['comparison']['basis'] as $basis) {
                    $values[] = $facts[$basis['fact_ref']]['value'];
                }
            }
            foreach ($block['context_refs'] as $ref) {
                foreach ($contexts[$ref]['facts'] as $fact) {
                    $refs = [...$refs, ...$fact['evidence_refs']];
                    $docs[] = $fact['document_ref'];
                    $values[] = $fact['value'];
                }
            }
            if (! $this->same(array_values(array_unique($refs)), $block['citation_refs'])
                || ! $this->same(array_values(array_unique($docs)), $block['related_document_refs'])) {
                return $this->invalid('citation_or_document_mismatch', $blocks);
            }
            $gaps = [];
            foreach ($block['related_finding_refs'] as $ref) {
                if ($findings[$ref]['type'] === 'research_gap') {
                    $gaps[$ref] = $findings[$ref]['gap_origin'];
                }
            }
            $declaredGaps = [];
            foreach ($block['gap_origins'] as $gap) {
                if (isset($declaredGaps[$gap['finding_ref']])) {
                    return $this->invalid('duplicate_gap_origin', $blocks);
                }
                $declaredGaps[$gap['finding_ref']] = $gap['origin'];
            }
            ksort($gaps);
            ksort($declaredGaps);
            if ($gaps !== $declaredGaps) {
                return $this->invalid('unjustified_or_misattributed_gap', $blocks);
            }
            preg_match_all('/\[D[0-9]+\]/u', $block['content'], $markers);
            $expectedMarkers = array_values(array_map(fn ($doc) => '['.$labels[$doc].']', $block['related_document_refs']));
            if (! $this->same(array_values(array_unique($markers[0])), $expectedMarkers)) {
                return $this->invalid('citation_label_mismatch', $blocks);
            }
            if ($block['block_type'] === 'heading') {
                if ($docs !== [] || $block['context_refs'] !== []) {
                    return $this->invalid('heading_has_scientific_links', $blocks);
                }

                continue;
            }
            if ($refs === []) {
                return $this->invalid('paragraph_without_documentary_support', $blocks);
            }
            $key = $this->normalize($block['content']);
            if (isset($seenText[$key])) {
                return $this->invalid('duplicate_paragraph', $blocks);
            }
            $seenText[$key] = true;
            $available = array_fill_keys($this->quantities(implode(' ', $values)), true);
            foreach ($this->quantities($block['content']) as $number) {
                if (! isset($available[$number])) {
                    return $this->invalid('unsupported_quantity', $blocks);
                }
            }
            $representedContexts = [...$representedContexts, ...$block['context_refs']];
            $integrated = $integrated || count($block['related_document_refs']) > 1;
        }
        if (! $integrated) {
            return $this->invalid('no_cross_document_block', $blocks);
        }
        $mandatory = array_column(array_values(array_filter($scope['protected_context'], fn ($item) => $item['mandatory'])), 'id');
        if (array_diff($mandatory, $representedContexts) !== []) {
            return $this->invalid('protected_opposition_not_represented', $blocks);
        }

        return ['schema_valid' => true, 'technical_valid' => true, 'error' => null, 'proposal' => $blocks,
            'writing_blocks' => $blocks, 'status' => 'draft_needs_semantic_review',
            'scientific_verification' => 'not_performed', 'semantic_review' => 'required',
            'scientifically_approved' => false,
            'semantic_checks_pending' => ['actual_cross_study_integration', 'citation_entailment', 'result_attribution_and_direction',
                'relevant_opposition_and_limits_coverage', 'declared_vs_inferred_gap_wording', 'scientific_scope_and_generalization']];
    }

    /** @param list<array<string, mixed>>|null $proposal
     * @return array<string, mixed>
     */
    public function invalid(string $reason, ?array $proposal = null): array
    {
        return ['schema_valid' => $proposal !== null, 'technical_valid' => false, 'error' => $reason,
            'proposal' => $proposal, 'writing_blocks' => [], 'status' => 'needs_review',
            'scientific_verification' => 'not_performed', 'semantic_review' => 'required', 'scientifically_approved' => false,
            'semantic_checks_pending' => []];
    }

    private function validBlock(mixed $block, mixed $object): bool
    {
        $lists = ['related_document_refs', 'related_finding_refs', 'citation_refs', 'axis_refs', 'source_fact_refs', 'context_refs'];
        $keys = ['block_type', 'position', 'content', ...$lists, 'gap_origins'];
        if (! $object instanceof \stdClass || ! $this->keys($block, $keys)
            || ! in_array($block['block_type'], ['heading', 'paragraph'], true)
            || ! is_int($block['position']) || $block['position'] < 1 || ! $this->text($block['content'])
            || ! is_array($object->gap_origins) || ! is_array($block['gap_origins']) || ! array_is_list($block['gap_origins'])) {
            return false;
        }
        foreach ($lists as $list) {
            if (! is_array($object->{$list}) || ! $this->refs($block[$list])) {
                return false;
            }
        }
        foreach ($block['gap_origins'] as $gap) {
            if (! $this->keys($gap, ['finding_ref', 'origin']) || ! $this->text($gap['finding_ref'])
                || mb_strlen($gap['finding_ref']) > 127 || ! in_array($gap['origin'], ['declared', 'inferred'], true)) {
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

    private function text(mixed $value): bool
    {
        return is_string($value) && mb_check_encoding($value, 'UTF-8') && trim($value) !== '';
    }

    private function refs(mixed $value): bool
    {
        if (! is_array($value) || ! array_is_list($value)) {
            return false;
        }
        foreach ($value as $ref) {
            if (! $this->text($ref) || mb_strlen($ref) > 127) {
                return false;
            }
        }

        return count($value) === count(array_unique($value));
    }

    /** @param list<string> $left
     * @param  list<string>  $right
     */
    private function same(array $left, array $right): bool
    {
        sort($left);
        sort($right);

        return $left === $right;
    }

    /** Numeric magnitudes only: signs, units, attribution and prose remain semantic checks.
     * @return list<string>
     */
    private function quantities(string $text): array
    {
        preg_match_all('/(?<![\pL\pN_\-])[-+]?\d+(?:[.,]\d+)?(?![\pL\pN_\-])/u', $text, $matches);

        return array_values(array_unique(array_map(function ($number) {
            $parts = explode('.', str_replace(',', '.', ltrim($number, '+-')), 2);
            $integer = ltrim($parts[0], '0');
            $decimal = rtrim($parts[1] ?? '', '0');

            return ($integer === '' ? '0' : $integer).($decimal === '' ? '' : '.'.$decimal);
        }, $matches[0])));
    }

    private function normalize(string $value): string
    {
        return trim(preg_replace('/[\s\p{Z}\x{FEFF}]+/u', ' ', $value) ?? '');
    }
}
