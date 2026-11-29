<?php

use App\Services\Evidence\PdfFragmentComparison;
use App\Services\Evidence\RetrievedEvidence;
use App\Services\Gemini\ProbeFixtures;
use Tests\Support\EvidenceRetrievalFixtures;
use Tests\TestCase;

pest()->extend(TestCase::class);

function evidenceEvaluation(array $annotation, ?array $response = null): array
{
    $bytes = (new ProbeFixtures)->all()['last-page']['bytes'];
    $remote = 'fileSearchStores/synthetic-evidence/documents/doc-1';

    return (new RetrievedEvidence)->evaluate($response ?? EvidenceRetrievalFixtures::response([$annotation]),
        [$remote => ['run_id' => 1, 'run_document_id' => 10, 'document_id' => 20, 'name' => 'last-page.pdf',
            'sha256' => hash('sha256', $bytes), 'bytes' => $bytes]], 'fileSearchStores/synthetic-evidence', 'gemini-4-hydrogen');
}

function evidenceAnnotation(): array
{
    return ['type' => 'file_citation', 'file_name' => 'fileSearchStores/synthetic-evidence/documents/doc-1',
        'source' => 'Final result: the LANTERN value is 418.', 'page_number' => 3];
}

test('retrieval keeps provider pages separate from physical pages and scientific truth', function () {
    $annotation = evidenceAnnotation();
    $result = evidenceEvaluation($annotation);
    expect($result['items'][0])->toMatchArray(['status' => 'attributable', 'document_id' => 20, 'run_document_id' => 10, 'page_nullable' => 3])
        ->and($result['items'][0]['comparison']['local_pages'])->toBe([3])
        ->and($result['scientific_verification'])->toBe('not_performed');
    unset($annotation['page_number']);
    $result = evidenceEvaluation($annotation);
    expect($result['items'][0]['page_nullable'])->toBeNull()
        ->and($result['items'][0]['comparison'])->toBe(['status' => 'located_page_unavailable', 'local_pages' => [3]]);
});

test('retrieval rejects or qualifies untrustworthy annotations', function (array $changes, string $status, string $reason) {
    $result = evidenceEvaluation(array_replace(evidenceAnnotation(), $changes));
    expect($result['items'][0])->toMatchArray(['status' => $status, 'reason' => $reason]);
})->with([
    'unknown document' => [['file_name' => 'fileSearchStores/synthetic-evidence/documents/unknown'], 'unverifiable', 'unknown_or_conflicting_document'],
    'foreign store' => [['document_uri' => 'fileSearchStores/foreign'], 'unverifiable', 'unknown_or_conflicting_document'],
    'conflicting identity' => [['document_uri' => 'fileSearchStores/synthetic-evidence/documents/doc-2'], 'unverifiable', 'unknown_or_conflicting_document'],
    'display name only' => [['file_name' => 'last-page.pdf'], 'unverifiable', 'unknown_or_conflicting_document'],
    'metadata foreign run' => [['custom_metadata' => ['run_id' => 2]], 'unverifiable', 'unknown_or_conflicting_document'],
    'metadata mismatch' => [['custom_metadata' => ['sha256' => str_repeat('0', 64)]], 'unverifiable', 'unknown_or_conflicting_document'],
    'missing fragment' => [['source' => null], 'insufficient', 'missing_fragment'],
    'empty fragment' => [['source' => ' '], 'insufficient', 'missing_fragment'],
    'invented fragment' => [['source' => 'The result is 999.'], 'unverifiable', 'fragment_not_located'],
    'discordant page' => [['page_number' => 1], 'unverifiable', 'page_discordant'],
    'out of range page' => [['page_number' => 100], 'unverifiable', 'page_discordant'],
    'string page' => [['page_number' => '3'], 'unverifiable', 'invalid_annotation'],
    'zero page' => [['page_number' => 0], 'unverifiable', 'invalid_annotation'],
    'wrong source type' => [['source' => []], 'unverifiable', 'invalid_annotation'],
    'invalid offsets' => [['start_index' => 0, 'end_index' => 999], 'unverifiable', 'invalid_annotation'],
    'missing offset pair' => [['start_index' => 0], 'unverifiable', 'invalid_annotation'],
]);

test('incomplete responses and no citations supply no usable evidence', function () {
    foreach (['incomplete', 'failed', 'cancelled', 'in_progress', 'requires_action', 'requires_continuation'] as $status) {
        $response = EvidenceRetrievalFixtures::response([evidenceAnnotation()]);
        $response['status'] = $status;
        $result = evidenceEvaluation([], $response);
        expect($result['candidate_count'])->toBe(0)->and($result['status'])->toBe('insufficient')
            ->and($result['raw_response'])->toBe($response);
    }
    $result = evidenceEvaluation([], EvidenceRetrievalFixtures::response([], 'NOT_FOUND'));
    expect($result['status'])->toBe('insufficient')->and($result['question_coverage'])->toBe('not_assessed');
});

test('malformed envelopes and conflicting tool provenance fail closed', function (string $field, mixed $value) {
    $response = EvidenceRetrievalFixtures::response([evidenceAnnotation()]);
    $response[$field] = $value;
    expect(fn () => evidenceEvaluation([], $response))->toThrow(InvalidArgumentException::class);
})->with([
    ['id', null], ['model', 'another-model'], ['status', 'unknown'], ['steps', 'invalid'],
    ['steps', [['type' => 'model_output', 'content' => 'invalid']]],
    ['tools', [['type' => 'file_search', 'file_search_store_names' => ['fileSearchStores/foreign']]]],
]);

test('byte offsets must fall on UTF-8 boundaries', function () {
    $annotation = array_replace(evidenceAnnotation(), ['start_index' => 1, 'end_index' => 2]);
    $result = evidenceEvaluation([], EvidenceRetrievalFixtures::response([$annotation], 'á'));
    expect($result['items'][0]['reason'])->toBe('invalid_annotation');
});

test('local comparison refuses changed PDFs and retains scan uncertainty', function () {
    $samples = (new ProbeFixtures)->all();
    $comparator = new PdfFragmentComparison;
    expect($comparator->compare($samples['text']['bytes'], str_repeat('0', 64), '731', 1)['status'])->toBe('original_mismatch')
        ->and($comparator->compare($samples['scan']['bytes'], hash('sha256', $samples['scan']['bytes']), '582', 1)['status'])->toBe('fragment_not_located');
});

test('File Search tool call identities must match and other tools are rejected', function () {
    $response = EvidenceRetrievalFixtures::response([evidenceAnnotation()]);
    array_unshift($response['steps'], ['type' => 'file_search_call', 'id' => 'call-1'], ['type' => 'file_search_result', 'call_id' => 'call-1']);
    expect(evidenceEvaluation([], $response)['candidate_count'])->toBe(1);
    $response['steps'][1]['call_id'] = 'foreign-call';
    expect(fn () => evidenceEvaluation([], $response))->toThrow(InvalidArgumentException::class);
    $response['steps'] = [['type' => 'google_search_call', 'id' => 'unrequested']];
    expect(fn () => evidenceEvaluation([], $response))->toThrow(InvalidArgumentException::class);
});

test('official full document URIs require an exact inventoried resource and never arbitrary URL suffixes', function () {
    $remote = 'fileSearchStores/synthetic-evidence/documents/doc-1';
    $annotation = evidenceAnnotation();
    unset($annotation['file_name'], $annotation['page_number']);
    $annotation['document_uri'] = 'https://generativelanguage.googleapis.com/v1beta/'.$remote;
    $item = evidenceEvaluation($annotation)['items'][0];
    expect($item['status'])->toBe('attributable')->and($item['page_nullable'])->toBeNull()
        ->and($item['comparison']['local_pages'])->toBe([3]);
    $annotation['document_uri'] = 'https://untrusted.invalid/'.$remote;
    expect(evidenceEvaluation($annotation)['items'][0]['status'])->toBe('unverifiable');
    unset($annotation['document_uri']);
    $annotation['custom_metadata'] = ['run_id' => 1, 'run_document_id' => 10, 'document_id' => 20];
    expect(evidenceEvaluation($annotation)['items'][0]['status'])->toBe('unverifiable');
});
