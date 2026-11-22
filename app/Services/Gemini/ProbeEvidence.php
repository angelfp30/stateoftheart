<?php

namespace App\Services\Gemini;

final class ProbeEvidence
{
    /**
     * Technical comparisons only: neither identity nor a quotation establishes scientific truth.
     *
     * @param  array<string, mixed>  $response
     * @param  array<string, string|array{local: string, store: string, sha256: string}>  $documents
     * @return array<string, mixed>
     */
    public function evaluate(array $response, array $documents, string $expected, ?string $fixture, ?int $page, bool $structured): array
    {
        $text = '';
        $citations = [];
        $unknown = false;
        foreach ($response['steps'] ?? [] as $step) {
            if (($step['type'] ?? null) !== 'model_output') {
                continue;
            }
            foreach ($step['content'] ?? [] as $block) {
                if (($block['type'] ?? null) !== 'text') {
                    continue;
                }
                $text .= $block['text'] ?? '';
                foreach ($block['annotations'] ?? [] as $citation) {
                    if (($citation['type'] ?? null) !== 'file_citation') {
                        continue;
                    }
                    $identity = $this->identify($citation, $documents);
                    $local = $identity['local'] ?? null;
                    $unknown = $unknown || $identity === null;
                    $source = $citation['source'] ?? null;
                    $hasSource = is_string($source) && trim($source) !== '';
                    $citations[] = ['document' => $local, 'remote' => $identity['remote'] ?? null,
                        'identity_status' => $identity === null ? 'unknown_or_conflicting' : 'identified',
                        'provider_file_name' => $citation['file_name'] ?? null,
                        'provider_document_uri' => $citation['document_uri'] ?? null,
                        'provider_metadata' => $citation['custom_metadata'] ?? null,
                        'provider_source' => $source, 'source_received' => $hasSource,
                        'expected_value_in_source' => $hasSource && $expected !== 'NOT_FOUND' ? preg_match('/(?<![\\pL\\pN])'.preg_quote($expected, '/').'(?![\\pL\\pN])/u', $source) === 1 : null,
                        'textual_verification' => 'requires_original_comparison_not_semantically_verified',
                        'provider_page' => $citation['page_number'] ?? null,
                        'expected_page' => $page,
                        'page_matches' => isset($citation['page_number']) && $page !== null ? $citation['page_number'] === $page : null,
                        'document_matches' => $fixture === null ? null : $fixture === $local,
                        'evidence_verified' => false,
                        'start_index_bytes' => $citation['start_index'] ?? null,
                        'end_index_bytes' => $citation['end_index'] ?? null];
                }
            }
        }
        $parsed = json_decode($text, true);
        $jsonValid = is_array($parsed) && array_keys($parsed) === ['answer'] && is_string($parsed['answer']);
        $answer = $structured && $jsonValid ? $parsed['answer'] : $text;
        $usage = $response['usage'] ?? null;
        $prices = config('gemini.prices');
        $rates = is_array($prices) && is_string($response['model'] ?? null) ? ($prices[$response['model']] ?? null) : null;
        $cost = $this->cost($usage, $rates);

        return ['response_status' => $response['status'] ?? null, 'response_text' => $text,
            'expected_answer' => $expected, 'answer_matches' => trim($answer) === $expected,
            'json_valid' => $structured ? $jsonValid : null,
            'citations' => $citations, 'unknown_reference' => $unknown,
            'documents_identified' => $citations !== [] && ! $unknown,
            'evidence_available' => ! $unknown && count(array_filter($citations, fn ($c) => $c['source_received'])) > 0,
            'evidence_verified' => false,
            'usage' => $usage, 'pricing_reference' => $rates, ...$cost,
            'scientific_verification' => 'not_performed',
            'page_semantics' => 'provider_value_unmodified; compare with physical PDF page during real trial'];
    }

    /**
     * Every supplied identity field must agree; names alone never establish provenance.
     *
     * @param  array<string, mixed>  $citation
     * @param  array<string, string|array{local: string, store: string, sha256: string}>  $documents
     * @return array{remote: string, local: string}|null
     */
    private function identify(array $citation, array $documents): ?array
    {
        $file = $citation['file_name'] ?? null;
        $uri = $citation['document_uri'] ?? null;
        if (($file !== null && ! is_string($file)) || ($uri !== null && ! is_string($uri))) {
            return null;
        }
        $matches = [];
        foreach ($documents as $remote => $record) {
            $local = is_string($record) ? $record : $record['local'];
            $store = is_string($record) ? null : $record['store'];
            if (($file !== null && ! in_array($file, [$remote, $local], true))
                || ($uri !== null && ! in_array($uri, [$remote, $store], true))) {
                continue;
            }
            $metadata = $citation['custom_metadata'] ?? null;
            if ($metadata !== null && (! is_array($metadata) || is_string($record)
                || ($metadata['probe_document'] ?? null) !== $local || ($metadata['sha256'] ?? null) !== $record['sha256']
                || ! preg_match('/^[a-f0-9]{64}$/D', $record['sha256']))) {
                continue;
            }
            $exact = $file === $remote || $uri === $remote;
            $composite = $store !== null && $uri === $store && $file === $local && $metadata !== null;
            if ($exact || $composite) {
                $matches[] = ['remote' => $remote, 'local' => $local];
            }
        }

        return count($matches) === 1 ? $matches[0] : null;
    }

    /** @return array{usage_valid: bool, cost_status: string, estimated_generation_usd: ?float, budget_generation_usd: ?float} */
    private function cost(mixed $usage, mixed $rates): array
    {
        $invalid = ['usage_valid' => false, 'cost_status' => 'invalid_or_missing_usage', 'estimated_generation_usd' => null, 'budget_generation_usd' => null];
        if (! is_array($usage) || ! is_array($rates) || ! isset($rates['input'], $rates['output'])) {
            return $invalid;
        }
        $sum = 0;
        foreach (['total_input_tokens', 'total_output_tokens', 'total_thought_tokens', 'total_tool_use_tokens'] as $key) {
            if (! isset($usage[$key]) || ! is_int($usage[$key]) || $usage[$key] < 0 || $usage[$key] > PHP_INT_MAX - $sum) {
                return $invalid;
            }
            $sum += $usage[$key];
        }
        if ((isset($usage['total_tokens']) && $usage['total_tokens'] !== $sum)
            || (isset($usage['total_cached_tokens']) && (! is_int($usage['total_cached_tokens']) || $usage['total_cached_tokens'] < 0 || $usage['total_cached_tokens'] > $usage['total_input_tokens']))) {
            return $invalid;
        }
        foreach (['input_tokens_by_modality', 'output_tokens_by_modality', 'tool_use_tokens_by_modality'] as $key) {
            foreach ($usage[$key] ?? [] as $modality) {
                if (($modality['modality'] ?? null) !== 'text') {
                    return $invalid;
                }
            }
        }
        $unpriced = $usage['total_tool_use_tokens'] > 0 || ($usage['total_cached_tokens'] ?? 0) > 0;
        $estimate = $unpriced ? null : ($usage['total_input_tokens'] * (float) $rates['input']
            + ($usage['total_output_tokens'] + $usage['total_thought_tokens']) * (float) $rates['output']) / 1000000;

        return ['usage_valid' => true, 'cost_status' => $unpriced ? 'tool_or_cache_billing_unconfirmed' : 'reference_estimate_not_invoice',
            'estimated_generation_usd' => $estimate,
            // Conservative allowance at the highest reviewed text rate; not a provider invoice.
            'budget_generation_usd' => $sum * max((float) $rates['input'], (float) $rates['output']) / 1000000];
    }
}
