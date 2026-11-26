<?php

namespace App\Services\Selection;

use JsonException;

final class P3ResultValidator
{
    /** @param array<string, mixed> $p2 Internally retained P2 result, including original P1.
     * @return array<string, mixed>
     */
    public function evaluate(string $json, array $p2): array
    {
        try {
            $containers = json_decode($json, false, 64, JSON_THROW_ON_ERROR);
            $plan = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $this->invalid('invalid_json');
        }
        if (! $this->validContainers($containers) || ! $this->validSchema($plan)) {
            return $this->invalid('invalid_plan_schema');
        }
        $facts = [];
        $evidence = [];
        $documents = [];
        foreach ($p2['p1_results'] as $document) {
            $documents[] = $document['document_ref'];
            foreach ($document['facts'] as $fact) {
                $facts[$fact['id']] = $fact;
            }
            foreach ($document['evidence'] as $item) {
                $evidence[$item['id']] = $item;
            }
        }
        $findings = array_column($p2['findings'], null, 'id');
        $factDecisions = array_column($plan['fact_decisions'], null, 'fact_ref');
        $findingDecisions = array_column($plan['finding_decisions'], null, 'finding_ref');
        if (count($factDecisions) !== count($plan['fact_decisions'])
            || count($findingDecisions) !== count($plan['finding_decisions'])
            || ! $this->same(array_keys($facts), array_keys($factDecisions))
            || ! $this->same(array_keys($findings), array_keys($findingDecisions))) {
            return $this->invalid('incomplete_or_foreign_decisions', $plan);
        }
        $validFacts = array_filter($facts, fn ($fact) => $this->supported($fact, $evidence));
        foreach ($factDecisions as $ref => $decision) {
            $support = isset($validFacts[$ref]) ? [$ref] : [];
            if (! $this->same($support, $decision['support_fact_refs'])) {
                return $this->invalid('invalid_decision_support', $plan);
            }
            if ($decision['selected'] && ! isset($validFacts[$ref])) {
                return $this->invalid('unsupported_fact_selected', $plan);
            }
            if (! $decision['selected'] && ! isset($validFacts[$ref])
                && ! in_array($decision['reason_code'], ['insufficient', 'unresolved'], true)) {
                return $this->invalid('unsupported_fact_exclusion_reason', $plan);
            }
            if ($decision['reason_code'] === 'redundant') {
                $target = $validFacts[$decision['redundant_with']] ?? null;
                if ($target === null || ! ($factDecisions[$target['id']]['selected'] ?? false)
                    || $target['id'] === $ref || $facts[$ref]['field_code'] !== $target['field_code']
                    || $this->normalize($facts[$ref]['accepted_value']) !== $this->normalize($target['accepted_value'])) {
                    return $this->invalid('unjustified_fact_redundancy', $plan);
                }
            }
        }
        foreach ($findingDecisions as $ref => $decision) {
            $finding = $findings[$ref];
            $support = array_values(array_unique(array_filter(array_column($finding['proposal']['comparison']['basis'], 'fact_ref'),
                fn ($id) => isset($validFacts[$id]))));
            if (! $this->same($support, $decision['support_fact_refs'])) {
                return $this->invalid('invalid_decision_support', $plan);
            }
            if ($decision['selected'] && ! $finding['candidate_for_p3']) {
                return $this->invalid('unresolved_finding_selected', $plan);
            }
            $opposition = $finding['proposal']['type'] === 'contradiction'
                || $finding['proposal']['gap_category'] === 'contradictory_evidence';
            if ($opposition && ! $finding['candidate_for_p3'] && $decision['reason_code'] !== 'unresolved') {
                return $this->invalid('contradiction_must_remain_unresolved', $plan);
            }
            if (! $decision['selected'] && $decision['reason_code'] === 'auxiliary') {
                return $this->invalid('finding_exclusion_requires_specific_criterion', $plan);
            }
            if ($decision['reason_code'] === 'redundant') {
                $target = $findings[$decision['redundant_with']] ?? null;
                if ($target === null || ! ($findingDecisions[$target['id']]['selected'] ?? false) || $target['id'] === $ref
                    || ! $this->equivalentBasis($finding['proposal'], $target['proposal'])) {
                    return $this->invalid('unjustified_finding_redundancy', $plan);
                }
            }
        }
        $chosenFacts = array_filter($factDecisions, fn ($decision) => $decision['selected']);
        $chosenFindings = array_filter($findingDecisions, fn ($decision) => $decision['selected']);
        $contextFacts = $chosenFacts;
        foreach ($chosenFindings as $ref => $decision) {
            foreach ($findings[$ref]['proposal']['comparison']['basis'] as $basis) {
                if (isset($validFacts[$basis['fact_ref']])) {
                    $contextFacts[$basis['fact_ref']] = true;
                }
            }
        }
        foreach ($contextFacts as $ref => $decision) {
            $fact = $facts[$ref];
            if ($fact['field_code'] !== 'C06') {
                continue;
            }
            $doc = $fact['proposal']['document_ref'];
            foreach (['C03', 'C07'] as $code) {
                $required = array_filter($validFacts, fn ($item) => $item['proposal']['document_ref'] === $doc && $item['field_code'] === $code);
                if ($required === [] || array_diff(array_keys($required), array_keys($contextFacts)) !== []) {
                    return $this->invalid('result_requires_method_and_limits', $plan);
                }
            }
            $group = $this->group($doc, $validFacts);
            if ($group !== null) {
                foreach ($validFacts as $other) {
                    if ($other['field_code'] === 'C06' && $this->group($other['proposal']['document_ref'], $validFacts) === $group
                        && ! isset($contextFacts[$other['id']])) {
                        return $this->invalid('selective_result_omission', $plan);
                    }
                }
            }
        }
        $assignedFacts = [];
        $assignedFindings = [];
        $axisKeys = [];
        $axisIds = [];
        $coverage = [];
        foreach ($plan['axes'] as $axis) {
            if (isset($axisIds[$axis['axis_ref']])) {
                return $this->invalid('duplicate_axis_ref', $plan);
            }
            $axisIds[$axis['axis_ref']] = true;
            if (array_diff($axis['fact_refs'], array_keys($chosenFacts)) !== []
                || array_diff($axis['finding_refs'], array_keys($chosenFindings)) !== []) {
                return $this->invalid('axis_uses_unselected_or_foreign_source', $plan);
            }
            $refs = [];
            $docs = [];
            foreach ($axis['fact_refs'] as $ref) {
                $refs = [...$refs, ...$facts[$ref]['evidence_refs']];
                $docs[] = $facts[$ref]['proposal']['document_ref'];
            }
            foreach ($axis['finding_refs'] as $ref) {
                $refs = [...$refs, ...$findings[$ref]['proposal']['evidence_refs']];
                $docs = [...$docs, ...$findings[$ref]['proposal']['related_document_refs']];
            }
            if (! $this->same(array_values(array_unique($refs)), $axis['evidence_refs'])) {
                return $this->invalid('axis_evidence_mismatch', $plan);
            }
            if (count(array_unique($docs)) < 2) {
                return $this->invalid('axis_requires_comparative_sources', $plan);
            }
            $keyParts = [$axis['fact_refs'], $axis['finding_refs']];
            sort($keyParts[0]);
            sort($keyParts[1]);
            $key = json_encode($keyParts, JSON_THROW_ON_ERROR);
            if (isset($axisKeys[$key])) {
                return $this->invalid('redundant_axis', $plan);
            }
            $axisKeys[$key] = true;
            $assignedFacts = [...$assignedFacts, ...$axis['fact_refs']];
            $assignedFindings = [...$assignedFindings, ...$axis['finding_refs']];
            $coverage = [...$coverage, ...$docs];
        }
        if (! $this->same(array_keys($chosenFacts), array_values(array_unique($assignedFacts)))
            || ! $this->same(array_keys($chosenFindings), array_values(array_unique($assignedFindings)))) {
            return $this->invalid('selected_source_not_planned', $plan);
        }
        $protected = array_keys(array_filter($findings, fn ($finding) => ! $finding['candidate_for_p3']
            || $finding['proposal']['uncertainty_note'] !== null
            || $finding['proposal']['comparison']['status'] !== 'comparable'));
        $coverageReport = [];
        foreach ($documents as $doc) {
            $coverageReport[$doc] = in_array($doc, $coverage, true) ? 'planned' : 'considered_not_planned';
        }

        return ['schema_valid' => true, 'error' => null, 'proposal' => $plan, 'frozen' => true,
            'selection_snapshot' => $plan, 'selection_sha256' => hash('sha256', json_encode($plan, JSON_THROW_ON_ERROR)),
            'ready_for_p4' => $plan['axes'] !== [], 'status' => $plan['axes'] === [] ? 'insufficient_evidence' : 'planned',
            'selected_fact_count' => count($chosenFacts), 'selected_finding_count' => count($chosenFindings),
            'protected_finding_refs' => $protected, 'document_coverage' => $coverageReport,
            'scientific_verification' => 'not_performed', 'semantic_review' => 'required'];
    }

    /** @param array<string, mixed>|null $proposal
     * @return array<string, mixed>
     */
    public function invalid(string $reason, ?array $proposal = null): array
    {
        return ['schema_valid' => $proposal !== null, 'error' => $reason, 'proposal' => $proposal,
            'frozen' => false, 'selection_snapshot' => null, 'selection_sha256' => null,
            'ready_for_p4' => false, 'status' => 'needs_review', 'selected_fact_count' => 0, 'selected_finding_count' => 0,
            'protected_finding_refs' => [], 'document_coverage' => [],
            'scientific_verification' => 'not_performed', 'semantic_review' => 'required'];
    }

    private function validContainers(mixed $root): bool
    {
        if (! $root instanceof \stdClass || ! is_array($root->finding_decisions ?? null)
            || ! is_array($root->fact_decisions ?? null) || ! is_array($root->axes ?? null)) {
            return false;
        }
        foreach ([...$root->finding_decisions, ...$root->fact_decisions] as $decision) {
            if (! $decision instanceof \stdClass || ! is_array($decision->support_fact_refs ?? null)) {
                return false;
            }
        }
        foreach ($root->axes as $axis) {
            if (! $axis instanceof \stdClass || ! is_array($axis->fact_refs ?? null)
                || ! is_array($axis->finding_refs ?? null) || ! is_array($axis->evidence_refs ?? null)) {
                return false;
            }
        }

        return true;
    }

    private function validSchema(mixed $plan): bool
    {
        if (! $this->keys($plan, ['finding_decisions', 'fact_decisions', 'axes'])) {
            return false;
        }
        foreach (['finding_decisions' => 'finding_ref', 'fact_decisions' => 'fact_ref'] as $list => $ref) {
            if (! is_array($plan[$list]) || ! array_is_list($plan[$list])) {
                return false;
            }
            foreach ($plan[$list] as $decision) {
                if (! $this->keys($decision, [$ref, 'selected', 'reason_code', 'reason', 'support_fact_refs', 'redundant_with'])
                    || ! $this->text($decision[$ref], 127) || ! is_bool($decision['selected'])
                    || ! in_array($decision['reason_code'], P3Prompt::REASONS, true)
                    || ! $this->text($decision['reason'], 2000) || ! $this->refs($decision['support_fact_refs'])
                    || ($decision['selected'] !== ($decision['reason_code'] === 'relevant'))
                    || ($decision['reason_code'] === 'redundant'
                        ? ! $this->text($decision['redundant_with'], 127) : $decision['redundant_with'] !== null)) {
                    return false;
                }
            }
        }
        if (! is_array($plan['axes']) || ! array_is_list($plan['axes'])) {
            return false;
        }
        foreach ($plan['axes'] as $axis) {
            if (! $this->keys($axis, ['axis_ref', 'title', 'purpose', 'finding_refs', 'fact_refs', 'evidence_refs', 'uncertainty_note'])
                || ! $this->text($axis['axis_ref'], 80) || preg_match('/\A[a-zA-Z][a-zA-Z0-9_-]*\z/', $axis['axis_ref']) !== 1
                || ! $this->text($axis['title'], 300) || ! $this->text($axis['purpose'], 2000)
                || ! $this->text($axis['uncertainty_note'], 2000)
                || ! $this->refs($axis['finding_refs']) || ! $this->refs($axis['fact_refs']) || ! $this->refs($axis['evidence_refs'])) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string, mixed> $fact
     * @param  array<string, array<string, mixed>>  $evidence
     */
    private function supported(array $fact, array $evidence): bool
    {
        if ($fact['assessment'] !== 'supported' || $fact['accepted_availability'] !== 'present'
            || ! is_string($fact['accepted_value']) || $fact['evidence_refs'] === []) {
            return false;
        }
        foreach ($fact['evidence_refs'] as $ref) {
            $item = $evidence[$ref] ?? null;
            if ($item === null || $item['status'] !== 'attributable' || $item['document_id'] !== $fact['document_id']
                || $item['run_document_id'] !== $fact['run_document_id']
                || ! str_contains($this->normalize($item['fragment']), $this->normalize($fact['accepted_value']))) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string, array<string, mixed>> $facts */
    private function group(string $doc, array $facts): ?string
    {
        $parts = [];
        foreach (['C02', 'C03', 'C04'] as $code) {
            $values = array_map(fn ($fact) => $this->normalize($fact['accepted_value']),
                array_filter($facts, fn ($fact) => $fact['proposal']['document_ref'] === $doc && $fact['field_code'] === $code));
            if ($values === []) {
                return null;
            }
            sort($values);
            $parts[] = $values;
        }

        return json_encode($parts, JSON_THROW_ON_ERROR);
    }

    /** @param array<string, mixed> $left
     * @param  array<string, mixed>  $right
     */
    private function equivalentBasis(array $left, array $right): bool
    {
        foreach (['type', 'gap_origin', 'gap_category', 'uncertainty_note'] as $key) {
            if ($left[$key] !== $right[$key]) {
                return false;
            }
        }

        return $left['comparison']['status'] === $right['comparison']['status']
            && $this->same($left['related_document_refs'], $right['related_document_refs'])
            && $this->same(array_column($left['comparison']['basis'], 'fact_ref'), array_column($right['comparison']['basis'], 'fact_ref'))
            && $this->same($left['evidence_refs'], $right['evidence_refs']);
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

        return count($value) === count(array_unique($value));
    }

    /** @param array<array-key, string> $left
     * @param  array<array-key, string>  $right
     */
    private function same(array $left, array $right): bool
    {
        sort($left);
        sort($right);

        return $left === $right;
    }

    private function normalize(string $value): string
    {
        return trim(preg_replace('/[\s\p{Z}\x{FEFF}]+/u', ' ', $value) ?? '');
    }
}
