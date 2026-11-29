<?php

namespace App\Services\Evidence;

use App\Services\FileSearch\ResourceNames;
use InvalidArgumentException;

final class RetrievedEvidence
{
    public const PROMPT_VERSION = 'retrieval-p0-v1';

    /** @param array<string, mixed> $response
     * @param  array<string, array{run_id: int, run_document_id: int, document_id: int, name: string, sha256: string, bytes: string}>  $documents
     * @return array<string, mixed>
     */
    public function evaluate(array $response, array $documents, string $store, string $model): array
    {
        $valid = is_string($response['id'] ?? null) && preg_match('/\A[a-zA-Z0-9_-]{1,512}\z/', $response['id']) === 1
            && ($response['model'] ?? null) === $model
            && in_array($response['status'] ?? null, ['completed', 'incomplete', 'failed', 'cancelled', 'in_progress', 'requires_action', 'requires_continuation'], true)
            && is_array($response['steps'] ?? null) && array_is_list($response['steps']);
        if (! $valid || ! ResourceNames::store($store)) {
            throw new InvalidArgumentException('Malformed retrieval envelope.');
        }
        if (isset($response['tools']) && $response['tools'] !== [['type' => 'file_search', 'file_search_store_names' => [$store], 'top_k' => 5]]) {
            throw new InvalidArgumentException('Conflicting retrieval provenance.');
        }
        $items = [];
        $calls = [];
        $results = [];
        foreach ($response['steps'] as $step) {
            if (! is_array($step) || ! is_string($step['type'] ?? null)) {
                throw new InvalidArgumentException('Malformed retrieval step.');
            }
            if (in_array($step['type'], ['file_search_call', 'file_search_result'], true)) {
                $field = $step['type'] === 'file_search_call' ? 'id' : 'call_id';
                $id = $step[$field] ?? null;
                if (! is_string($id) || preg_match('/\A[a-zA-Z0-9_-]{1,512}\z/', $id) !== 1
                    || ($field === 'id' ? isset($calls[$id]) : (! isset($calls[$id]) || isset($results[$id])))) {
                    throw new InvalidArgumentException('Invalid File Search call linkage.');
                }
                if ($field === 'id') {
                    $calls[$id] = true;
                } else {
                    $results[$id] = true;
                }

                continue;
            }
            if ($step['type'] !== 'model_output') {
                throw new InvalidArgumentException('Unsupported retrieval step.');
            }
            if (! is_array($step['content'] ?? null) || ! array_is_list($step['content'])) {
                throw new InvalidArgumentException('Malformed model content.');
            }
            foreach ($step['content'] as $block) {
                if (! is_array($block) || ($block['type'] ?? null) !== 'text' || ! is_string($block['text'] ?? null)
                    || ! mb_check_encoding($block['text'], 'UTF-8') || ! is_array($block['annotations'] ?? [])
                    || ! array_is_list($block['annotations'] ?? [])) {
                    throw new InvalidArgumentException('Malformed retrieval text.');
                }
                foreach ($block['annotations'] ?? [] as $annotation) {
                    $items[] = $this->candidate($annotation, $block['text'], $documents, $store);
                }
            }
        }
        $complete = $response['status'] === 'completed';
        // Keep partial observations, but never promote an unfinished response to usable evidence.
        if (! $complete) {
            foreach ($items as &$item) {
                $item['status'] = 'insufficient';
                $item['reason'] = 'response_not_completed';
            }
            unset($item);
        }
        $attributable = count(array_filter($items, fn ($item) => $item['status'] === 'attributable'));

        return ['schema_version' => 1, 'prompt_version' => self::PROMPT_VERSION,
            'response_status' => $response['status'], 'interaction_id' => $response['id'],
            'status' => $attributable > 0 ? 'attributable' : (count(array_filter($items, fn ($item) => $item['status'] === 'unverifiable')) > 0 && $complete ? 'unverifiable' : 'insufficient'),
            'candidate_count' => $attributable, 'items' => $items,
            'scientific_verification' => 'not_performed', 'question_coverage' => 'not_assessed',
            'raw_response' => $response];
    }

    /**
     * @param  array<string, array{run_id: int, run_document_id: int, document_id: int, name: string, sha256: string, bytes: string}>  $documents
     * @return array<string, mixed>
     */
    private function candidate(mixed $annotation, string $text, array $documents, string $store): array
    {
        $item = ['status' => 'unverifiable', 'reason' => 'invalid_annotation', 'run_document_id' => null,
            'document_id' => null, 'sha256' => null, 'provider_ref' => null, 'fragment' => null,
            'page_nullable' => null, 'section_nullable' => null, 'locator' => null,
            'comparison' => null, 'provider_annotation' => $annotation, 'scientific_verification' => 'not_performed'];
        if (! is_array($annotation) || ($annotation['type'] ?? null) !== 'file_citation') {
            return $item;
        }
        $page = $annotation['page_number'] ?? null;
        $source = $annotation['source'] ?? null;
        if (($page !== null && (! is_int($page) || $page < 1))
            || ($source !== null && (! is_string($source) || ! mb_check_encoding($source, 'UTF-8')))) {
            return $item;
        }
        $start = $annotation['start_index'] ?? null;
        $end = $annotation['end_index'] ?? null;
        if (($start !== null || $end !== null) && (! is_int($start) || ! is_int($end)
            || $start < 0 || $end <= $start || $end > strlen($text)
            || ! mb_check_encoding(substr($text, 0, $start), 'UTF-8')
            || ! mb_check_encoding(substr($text, $start, $end - $start), 'UTF-8'))) {
            return $item;
        }
        $item['fragment'] = $source;
        $item['page_nullable'] = $page;
        $item['locator'] = ['start_index_bytes' => $start, 'end_index_bytes' => $end];
        $file = $annotation['file_name'] ?? null;
        $uri = $annotation['document_uri'] ?? null;
        if (is_string($uri) && str_starts_with($uri, 'https://generativelanguage.googleapis.com/v1beta/')) {
            $candidate = substr($uri, strlen('https://generativelanguage.googleapis.com/v1beta/'));
            $uri = array_key_exists($candidate, $documents) ? $candidate : $uri;
        }
        $matches = [];
        foreach ($documents as $remote => $document) {
            // Exact provider resource required. Display names alone never establish identity.
            if (($file !== $remote && $uri !== $remote)
                || ($file !== null && ! in_array($file, [$remote, $document['name']], true))
                || ($uri !== null && ! in_array($uri, [$remote, $store], true))) {
                continue;
            }
            $metadata = $annotation['custom_metadata'] ?? null;
            if ($metadata !== null && (! is_array($metadata)
                || (array_key_exists('run_id', $metadata) && $metadata['run_id'] !== $document['run_id'])
                || (array_key_exists('sha256', $metadata) && $metadata['sha256'] !== $document['sha256'])
                || (array_key_exists('run_document_id', $metadata) && $metadata['run_document_id'] !== $document['run_document_id'])
                || (array_key_exists('document_id', $metadata) && $metadata['document_id'] !== $document['document_id']))) {
                continue;
            }
            $matches[$remote] = $document;
        }
        if (count($matches) !== 1) {
            $item['reason'] = 'unknown_or_conflicting_document';

            return $item;
        }
        $remote = array_key_first($matches);
        $document = $matches[$remote];
        $item = array_replace($item, array_intersect_key($document, array_flip(['run_document_id', 'document_id', 'sha256'])), ['provider_ref' => $remote]);
        if ($source === null || trim($source) === '') {
            return array_replace($item, ['status' => 'insufficient', 'reason' => 'missing_fragment']);
        }
        $comparison = (new PdfFragmentComparison)->compare($document['bytes'], $document['sha256'], $source, $page);

        return array_replace($item, ['comparison' => $comparison, 'reason' => $comparison['status'],
            'status' => in_array($comparison['status'], ['page_matches', 'located_page_unavailable'], true) ? 'attributable' : 'unverifiable']);
    }
}
