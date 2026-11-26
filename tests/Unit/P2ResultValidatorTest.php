<?php

use App\Services\Comparison\P2Prompt;
use App\Services\Comparison\P2ResultValidator;
use Tests\Support\P2Fixtures;
use Tests\TestCase;

pest()->extend(TestCase::class);

function p2Evaluate(array $rows, ?array $documents = null): array
{
    return (new P2ResultValidator)->evaluate(json_encode($rows, JSON_THROW_ON_ERROR), $documents ?? P2Fixtures::unitDocuments());
}

test('P2 accepts documentary links without certifying science or selecting findings', function () {
    $documents = P2Fixtures::unitDocuments();
    $row = P2Fixtures::row($documents, ['C03', 'C06']);
    $result = p2Evaluate([$row]);
    expect($result['candidate_count'])->toBe(1)
        ->and($result['findings'][0])->toMatchArray(['assessment' => 'traceable', 'candidate_for_p3' => true,
            'relation_confirmed' => false, 'semantic_review' => 'required', 'scientific_verification' => 'not_performed'])
        ->and($result['findings'][0]['proposal'])->toBe($row)
        ->and(array_key_exists('selected', $result['findings'][0]))->toBeFalse();
    $snapshot = P2Prompt::snapshot();
    expect($snapshot['content_hash'])->toBe(hash('sha256', json_encode([P2Prompt::INSTRUCTION, P2Prompt::schema()], JSON_THROW_ON_ERROR)))
        ->and($snapshot['version'])->toBe('p2-comparative-v1');
});

test('P2 permits zero findings and more than twenty without quotas', function () {
    expect(p2Evaluate([]))->toMatchArray(['schema_valid' => true, 'status' => 'no_findings', 'findings' => [], 'candidate_count' => 0]);
    $rows = [];
    foreach (range('a', 'z') as $letter) {
        $rows[] = P2Fixtures::row(P2Fixtures::unitDocuments(), ['C03'], ['description' => 'Relación '.$letter]);
    }
    expect(p2Evaluate($rows)['candidate_count'])->toBe(26);
});

test('P2 preserves all comparability classes as proposals', function (string $status) {
    $row = P2Fixtures::row(P2Fixtures::unitDocuments(), ['C03', 'C06']);
    $row['comparison']['status'] = $status;
    $result = p2Evaluate([$row]);
    expect($result['candidate_count'])->toBe(1)
        ->and($result['findings'][0]['proposal']['comparison']['status'])->toBe($status);
})->with(['comparable', 'complementary', 'not_comparable', 'undetermined']);

test('P2 quarantines broken documentary links and unsupported facts', function (string $case, string $reason) {
    $documents = P2Fixtures::unitDocuments();
    $row = P2Fixtures::row($documents, ['C03', 'C06']);
    switch ($case) {
        case 'foreign_document': $row['related_document_refs'][] = 'document:999';
            break;
        case 'one_document': $row['related_document_refs'] = ['document:10'];
            break;
        case 'unknown_fact': $row['comparison']['basis'][0]['fact_ref'] = 'unknown';
            break;
        case 'unsupported_fact': $documents[0]['facts'][1]['assessment'] = 'unverifiable';
            break;
        case 'absent_fact': $documents[0]['facts'][1]['accepted_availability'] = 'not_declared';
            break;
        case 'invented_quote': $row['comparison']['basis'][1]['quote'] = '8 puntos';
            break;
        case 'extra_citation': $row['evidence_refs'][] = 'unknown';
            break;
        case 'omitted_citation': array_pop($row['evidence_refs']);
            break;
        case 'wrong_provenance': $documents[0]['evidence'][1]['document_id'] = 999;
            break;
        case 'wrong_run_document': $documents[0]['evidence'][1]['run_document_id'] = 999;
            break;
        case 'bad_source': $documents[0]['evidence'][1]['status'] = 'unverifiable';
            break;
        case 'duplicate_basis': $row['comparison']['basis'][] = $row['comparison']['basis'][0];
            break;
        case 'uncovered_document': $row['comparison']['basis'] = array_slice($row['comparison']['basis'], 0, 2);
            break;
        case 'no_basis': $row['comparison']['basis'] = [];
            break;
        case 'no_citations': $row['evidence_refs'] = [];
            break;
        case 'uncertainty': $row['comparison']['status'] = 'undetermined';
            $row['uncertainty_note'] = null;
            break;
        case 'invented_number': $row['description'] = 'Mejora de 999 puntos.';
            break;
    }
    $result = p2Evaluate([$row], $documents);
    expect($result['schema_valid'])->toBeTrue()->and($result['candidate_count'])->toBe(0)
        ->and($result['findings'][0]['reason'])->toBe($reason)
        ->and($result['findings'][0]['proposal'])->toBe($row);
})->with([
    ['foreign_document', 'foreign_document'], ['one_document', 'insufficient_documents'],
    ['unknown_fact', 'invalid_p1_fact'], ['unsupported_fact', 'invalid_p1_fact'], ['absent_fact', 'invalid_p1_fact'],
    ['invented_quote', 'quote_not_in_p1_value'], ['extra_citation', 'evidence_basis_mismatch'],
    ['omitted_citation', 'evidence_basis_mismatch'], ['wrong_provenance', 'invalid_documentary_link'],
    ['wrong_run_document', 'invalid_documentary_link'], ['bad_source', 'invalid_documentary_link'],
    ['duplicate_basis', 'duplicate_basis'], ['uncovered_document', 'uncovered_document'],
    ['no_basis', 'no_documentary_support'], ['no_citations', 'no_documentary_support'],
    ['uncertainty', 'uncertainty_required'], ['invented_number', 'unsupported_number'],
]);

test('P2 preserves signs and numeric boundaries in quotations and claims', function (string $quote, string $source) {
    $documents = P2Fixtures::unitDocuments();
    $documents[0]['facts'][4]['accepted_value'] = $source;
    $documents[0]['facts'][4]['value'] = $source;
    $documents[0]['evidence'][4]['fragment'] = $source;
    $row = P2Fixtures::row($documents, ['C06']);
    $row['comparison']['basis'][0]['quote'] = $quote;
    expect(p2Evaluate([$row], $documents)['findings'][0]['reason'])->toBe('quote_not_in_p1_value');
})->with([['8 puntos', '18 puntos'], ['8 puntos', '1.8 puntos'], ['3 puntos', '-3 puntos'], ['3 puntos', '+3 puntos']]);

test('P2 never confirms contradictions from numerical differences alone', function () {
    $row = P2Fixtures::row(P2Fixtures::unitDocuments(), ['C03', 'C06'], ['type' => 'contradiction']);
    expect(p2Evaluate([$row])['findings'][0]['reason'])->toBe('contradiction_requires_comparison_dimensions');
    $row['comparison']['status'] = 'not_comparable';
    expect(p2Evaluate([$row])['findings'][0]['reason'])->toBe('contradiction_requires_comparability');
    $row = P2Fixtures::row(P2Fixtures::unitDocuments(), ['C02', 'C03', 'C04', 'C05', 'C06', 'C07'], ['type' => 'contradiction']);
    $result = p2Evaluate([$row]);
    expect($result['candidate_count'])->toBe(0)
        ->and($result['findings'][0]['reason'])->toBe('opposition_requires_semantic_review')
        ->and($result['findings'][0]['relation_confirmed'])->toBeFalse();
});

test('P2 separates declared gaps from cross-document inference', function () {
    $documents = P2Fixtures::unitDocuments();
    $row = P2Fixtures::row([$documents[0]], ['C09'], ['type' => 'research_gap', 'gap_origin' => 'declared', 'gap_category' => 'knowledge']);
    expect(p2Evaluate([$row])['candidate_count'])->toBe(1);
    $wrong = P2Fixtures::row([$documents[0]], ['C07'], ['type' => 'research_gap', 'gap_origin' => 'declared', 'gap_category' => 'knowledge']);
    expect(p2Evaluate([$wrong])['findings'][0]['reason'])->toBe('declared_gap_requires_c09');
    $inferred = P2Fixtures::row($documents, ['C03', 'C07'], ['type' => 'research_gap', 'gap_origin' => 'inferred', 'gap_category' => 'methodological']);
    expect(p2Evaluate([$inferred])['candidate_count'])->toBe(1);
    $inferred['uncertainty_note'] = null;
    expect(p2Evaluate([$inferred])['findings'][0]['reason'])->toBe('uncertainty_required');
    $wrong = P2Fixtures::row($documents, ['C03'], ['type' => 'research_gap', 'gap_origin' => 'inferred', 'gap_category' => 'methodological']);
    expect(p2Evaluate([$wrong])['findings'][0]['reason'])->toBe('inferred_gap_requires_cross_evidence');
    $wrong['gap_category'] = 'contradictory_evidence';
    $wrong['comparison']['status'] = 'not_comparable';
    expect(p2Evaluate([$wrong])['candidate_count'])->toBe(0);
});

test('P2 rejects malformed and mixed structural output atomically', function (string $case) {
    $row = P2Fixtures::row(P2Fixtures::unitDocuments(), ['C03']);
    $bad = $row;
    switch ($case) {
        case 'extra_key': $bad['selected'] = true;
            break;
        case 'missing_key': unset($bad['justification']);
            break;
        case 'invalid_type': $bad['type'] = 'complementary';
            break;
        case 'invalid_category': $bad['type'] = 'research_gap';
            $bad['gap_origin'] = 'declared';
            $bad['gap_category'] = 'unknown';
            break;
        case 'irrelevant_gap': $bad['gap_origin'] = 'inferred';
            break;
        case 'duplicate_ref': $bad['evidence_refs'][] = $bad['evidence_refs'][0];
            break;
        case 'duplicate_doc': $bad['related_document_refs'][] = $bad['related_document_refs'][0];
            break;
        case 'extra_comparison_key': $bad['comparison']['confirmed'] = true;
            break;
        case 'bad_quote': $bad['comparison']['basis'][0]['quote'] = '';
            break;
        case 'bad_status': $bad['comparison']['status'] = 'confirmed';
            break;
        case 'bad_list': $bad['evidence_refs'] = ['named' => 'ref'];
            break;
    }
    $result = p2Evaluate([$row, $bad]);
    expect($result)->toMatchArray(['schema_valid' => false, 'error' => 'invalid_row_schema', 'findings' => [], 'candidate_count' => 0]);
})->with(['extra_key', 'missing_key', 'invalid_type', 'invalid_category', 'irrelevant_gap', 'duplicate_ref', 'duplicate_doc', 'extra_comparison_key', 'bad_quote', 'bad_status', 'bad_list']);

test('P2 detects repeated findings despite document order or whitespace', function () {
    $row = P2Fixtures::row(P2Fixtures::unitDocuments(), ['C03']);
    $duplicate = $row;
    $duplicate['related_document_refs'] = array_reverse($row['related_document_refs']);
    $duplicate['description'] = '  '.$row['description']."\n";
    expect(p2Evaluate([$row, $duplicate])['error'])->toBe('duplicate_finding');
});

test('P2 rejects invalid JSON and non-list roots', function (string $json) {
    expect((new P2ResultValidator)->evaluate($json, [])['schema_valid'])->toBeFalse();
})->with(['{broken', '{}', '{"0":{}}', 'null', 'true']);

test('P2 handles trends conservatively and keeps all five gap categories', function () {
    $documents = P2Fixtures::unitDocuments();
    $trend = P2Fixtures::row($documents, ['C03', 'C06', 'C07'], ['type' => 'trend']);
    expect(p2Evaluate([$trend])['candidate_count'])->toBe(1);
    $trend['comparison']['status'] = 'not_comparable';
    expect(p2Evaluate([$trend])['findings'][0]['reason'])->toBe('trend_requires_comparability');
    $trend = P2Fixtures::row($documents, ['C03'], ['type' => 'trend']);
    expect(p2Evaluate([$trend])['findings'][0]['reason'])->toBe('trend_requires_results_and_limits');
    foreach (['methodological', 'theoretical', 'population_sample', 'knowledge'] as $category) {
        $gap = P2Fixtures::row($documents, ['C03', 'C07'], ['type' => 'research_gap',
            'gap_origin' => 'inferred', 'gap_category' => $category]);
        expect(p2Evaluate([$gap])['candidate_count'])->toBe(1);
    }
    $gap = P2Fixtures::row($documents, ['C02', 'C03', 'C04', 'C05', 'C06', 'C07'], [
        'type' => 'research_gap', 'gap_origin' => 'inferred', 'gap_category' => 'contradictory_evidence']);
    expect(p2Evaluate([$gap])['findings'][0]['reason'])->toBe('opposition_requires_semantic_review');
});

test('P2 distinguishes protocol identifiers from scientific quantities', function () {
    $documents = P2Fixtures::unitDocuments();
    foreach ($documents as &$document) {
        $document['facts'][1]['accepted_value'] = 'Método: Protocolo P-COMP-1.';
        $document['facts'][1]['value'] = 'Método: Protocolo P-COMP-1.';
        $document['evidence'][1]['fragment'] = 'Método: Protocolo P-COMP-1.';
    }
    unset($document);
    $row = P2Fixtures::row($documents, ['C03'], ['justification' => 'Se compara el protocolo P-COMP-1.']);
    expect(p2Evaluate([$row], $documents)['candidate_count'])->toBe(1);
});
