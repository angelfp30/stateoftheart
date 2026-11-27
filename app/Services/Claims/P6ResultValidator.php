<?php

namespace App\Services\Claims;

use App\Services\Utilization\P5ResultValidator;
use JsonException;

/** Technical localization and provenance only; evidence_status remains a model proposal. */
final class P6ResultValidator
{
    /** @param array<string, mixed> $p5 Internally retained session result, not external authority.
     * @return array<string, mixed>
     */
    public function project(array $p5): array
    {
        $p4 = $p5['p4_result'];
        $scope = (new P5ResultValidator)->project($p4);
        $evidence = [];
        foreach ($p4['p3_result']['p2_result']['p1_results'] as $document) {
            foreach ($document['evidence'] as $item) {
                $comparison = $item['comparison'] ?? null;
                $localPages = $comparison['local_pages'] ?? [];
                $page = $item['page_nullable'] ?? null;
                $attributable = $item['status'] === 'attributable'
                    && $document['document_ref'] === 'document:'.$item['document_id']
                    && $item['run_document_id'] === $document['run_document_id'];
                $located = $attributable && in_array($comparison['status'] ?? null, ['page_matches', 'located_page_unavailable'], true);
                $evidence[] = ['id' => $item['id'], 'document_ref' => $document['document_ref'],
                    'document_id' => $item['document_id'], 'run_document_id' => $item['run_document_id'],
                    'original_sha256' => $document['original_sha256'], 'fragment' => $item['fragment'],
                    'page_nullable' => $located && ($comparison['status'] ?? null) === 'page_matches'
                        && is_int($page) && $page > 0 && in_array($page, $localPages, true) ? $page : null,
                    'provider_page_nullable' => $page, 'verified_local_pages' => $located ? $localPages : [],
                    'provider_ref' => $item['provider_ref'] ?? null, 'locator' => $item['locator'] ?? null,
                    'reference_valid' => $attributable, 'fragment_located' => $located,
                    'comparison' => $comparison];
            }
        }

        return ['p4_result_ref' => $p4['id'], 'p5_result_ref' => $p5['id'], 'blocks_sha256' => $p4['blocks_sha256'],
            'writing_blocks' => $p4['writing_blocks'], 'sources' => $scope['sources'], 'evidence' => $evidence,
            'documents' => $p4['writing_scope']['documents'], 'protected_context' => $scope['protected_context'],
            'p5_technical_valid' => $p5['technical_valid'], 'p5_usage_matches' => $p5['usage_matches']];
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
            return $this->invalid('invalid_claim_list');
        }
        $blocks = array_column($scope['writing_blocks'], null, 'id');
        $evidence = array_column($scope['evidence'], null, 'id');
        $findings = array_column(array_values(array_filter($scope['sources'], fn ($source) => $source['source_type'] === 'finding')), null, 'source_ref');
        $labels = array_column($scope['documents'], 'document_ref', 'label');
        $claims = [];
        $seen = [];
        $hasReferenceErrors = false;
        foreach ($rows as $index => $row) {
            if (! $this->validRow($row, $objects[$index])) {
                return $this->invalid('invalid_claim_schema');
            }
            $block = $blocks[$row['block_ref']] ?? null;
            if ($block === null || $block['block_type'] !== 'paragraph') {
                return $this->invalid('unknown_or_nonparagraph_block', $rows);
            }
            $text = $this->normalize($block['content']);
            $quote = $this->normalize($row['source_text']);
            if (! str_contains($text, $quote)) {
                return $this->invalid('unlocatable_source_text', $rows);
            }
            $signature = json_encode([$row['block_ref'], $quote, $this->normalize($row['claim_text'])], JSON_THROW_ON_ERROR);
            if (isset($seen[$signature])) {
                return $this->invalid('duplicate_claim', $rows);
            }
            $seen[$signature] = true;
            $errors = [];
            $warnings = [];
            $links = [];
            foreach ($row['candidate_evidence_refs'] as $ref) {
                $item = $evidence[$ref] ?? null;
                if ($item === null || ! $item['reference_valid']) {
                    $errors[] = ['code' => 'unknown_or_foreign_evidence', 'reference' => $ref];

                    continue;
                }
                $links[] = $item;
                if (! $item['fragment_located'] || $item['page_nullable'] === null) {
                    $warnings[] = ['code' => 'fragment_or_provider_page_unverified', 'reference' => $ref];
                }
            }
            foreach ($row['related_finding_refs'] as $ref) {
                if (! isset($findings[$ref])) {
                    $errors[] = ['code' => 'unknown_finding', 'reference' => $ref];
                } elseif (! $findings[$ref]['selected']) {
                    $warnings[] = ['code' => 'unselected_finding_not_promoted', 'reference' => $ref];
                }
            }
            preg_match_all('/\[D[0-9]+\]/u', $row['source_text'], $markers);
            $linkedDocuments = array_column($links, 'document_ref');
            foreach (array_unique($markers[0]) as $marker) {
                $document = $labels[trim($marker, '[]')] ?? null;
                if ($document === null) {
                    $warnings[] = ['code' => 'unknown_citation_label', 'reference' => $marker];
                } elseif (! in_array($document, $linkedDocuments, true)) {
                    $warnings[] = ['code' => 'citation_candidate_document_mismatch', 'reference' => $marker];
                }
            }
            if ($links === []) {
                $warnings[] = ['code' => 'no_identifiable_candidate_support', 'reference' => null];
            }
            $numbers = $this->numbers(implode(' ', array_column($links, 'fragment')));
            foreach (array_diff($this->numbers($row['claim_text']), $numbers) as $number) {
                $warnings[] = ['code' => 'numeric_token_not_in_candidates', 'reference' => $number];
            }
            // Lexical trigger only: no automatic finding of an unjustified generalization.
            if (preg_match('/\b(todos los estudios|siempre|universal|demuestra causalidad)\b/iu', $row['claim_text']) === 1) {
                $warnings[] = ['code' => 'scope_wording_requires_semantic_review', 'reference' => null];
            }
            $hasReferenceErrors = $hasReferenceErrors || $errors !== [];
            $claims[] = [...$row, 'evidence_links' => $links, 'reference_errors' => $errors, 'warnings' => $warnings,
                'source_localization_verified' => true, 'evidence_status_is_proposal' => true,
                'semantic_review' => 'required', 'scientific_verification' => 'not_performed'];
        }

        return ['schema_valid' => true, 'technical_valid' => ! $hasReferenceErrors,
            'error' => $hasReferenceErrors ? 'invalid_candidate_references' : null,
            'proposal' => $rows, 'claims' => $claims, 'coverage' => $this->coverage($scope['writing_blocks'], $claims),
            'status' => 'claims_need_review', 'semantic_review' => 'required',
            'scientifically_approved' => false, 'scientific_verification' => 'not_performed',
            'semantic_checks_pending' => ['atomicity_and_complete_scientific_coverage', 'claim_source_text_fidelity',
                'entailment_and_attribution', 'numbers_direction_units_and_scope', 'protected_opposition_limits_and_uncertainty']];
    }

    /** @param list<array<string, mixed>> $blocks
     * @param  list<array<string, mixed>>  $claims
     * @return list<array<string, mixed>>
     */
    private function coverage(array $blocks, array $claims): array
    {
        $coverage = [];
        foreach ($blocks as $block) {
            if ($block['block_type'] !== 'paragraph') {
                continue;
            }
            $text = $this->normalize($block['content']);
            $intervals = [];
            $claimPositions = [];
            foreach ($claims as $index => $claim) {
                if ($claim['block_ref'] !== $block['id']) {
                    continue;
                }
                $claimPositions[] = $index;
                $quote = $this->normalize($claim['source_text']);
                $offset = 0;
                while (($position = strpos($text, $quote, $offset)) !== false) {
                    $intervals[] = [$position, $position + strlen($quote)];
                    $offset = $position + strlen($quote);
                }
            }
            sort($intervals);
            $cursor = 0;
            $uncovered = [];
            foreach ($intervals as [$start, $end]) {
                if ($start > $cursor) {
                    $uncovered[] = substr($text, $cursor, $start - $cursor);
                }
                $cursor = max($cursor, $end);
            }
            if ($cursor < strlen($text)) {
                $uncovered[] = substr($text, $cursor);
            }
            $uncovered = array_values(array_filter($uncovered, fn ($segment) => $this->normalize($segment) !== ''));
            $coverage[] = ['block_ref' => $block['id'], 'claim_positions' => $claimPositions,
                'status' => $claimPositions === [] ? 'no_claims_proposed' : ($uncovered === [] ? 'text_spans_covered' : 'uncovered_text'),
                'uncovered_segments' => $uncovered, 'semantic_coverage' => 'not_verified', 'review_required' => true];
        }

        return $coverage;
    }

    /** @param list<array<string, mixed>>|null $proposal
     * @return array<string, mixed>
     */
    public function invalid(string $reason, ?array $proposal = null): array
    {
        return ['schema_valid' => $proposal !== null, 'technical_valid' => false, 'error' => $reason,
            'proposal' => $proposal, 'claims' => [], 'coverage' => [], 'status' => 'needs_review',
            'semantic_review' => 'required', 'scientifically_approved' => false,
            'scientific_verification' => 'not_performed', 'semantic_checks_pending' => []];
    }

    private function validRow(mixed $row, mixed $object): bool
    {
        $keys = ['claim_text', 'source_text', 'block_ref', 'candidate_evidence_refs', 'related_finding_refs', 'evidence_status', 'assessment_note'];
        if (! $object instanceof \stdClass || ! is_array($row) || count($row) !== count($keys)
            || array_diff(array_keys($row), $keys) !== []
            || ! in_array($row['evidence_status'], ['sufficient', 'partial', 'ambiguous', 'absent', 'contradictory'], true)) {
            return false;
        }
        foreach (['claim_text', 'source_text', 'block_ref', 'assessment_note'] as $key) {
            if (! $this->text($row[$key])) {
                return false;
            }
        }
        foreach (['candidate_evidence_refs', 'related_finding_refs'] as $key) {
            if (! is_array($object->{$key}) || ! is_array($row[$key]) || ! array_is_list($row[$key])) {
                return false;
            }
            foreach ($row[$key] as $ref) {
                if (! $this->text($ref)) {
                    return false;
                }
            }
            if (count($row[$key]) !== count(array_unique($row[$key]))) {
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
        return trim(preg_replace('/[\s\p{Z}\x{FEFF}]+/u', ' ', $value) ?? '');
    }

    /** Lexical magnitudes/signs only. Presence in a page is not correct scientific attribution.
     * @return list<string>
     */
    private function numbers(string $text): array
    {
        $text = preg_replace('/\[D[0-9]+\]/u', '', $text) ?? '';
        preg_match_all('/(?<![\pL\pN_])[-+]?\d+(?:[.,]\d+)?(?![\pL\pN_])/u', $text, $matches);

        return array_values(array_unique(array_map(fn ($number) => str_replace(',', '.', ltrim($number, '+')), $matches[0])));
    }
}
