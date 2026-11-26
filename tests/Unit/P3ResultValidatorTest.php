<?php

use App\Services\Selection\P3Prompt;
use App\Services\Selection\P3ResultValidator;
use Tests\Support\P3Fixtures;
use Tests\TestCase;

pest()->extend(TestCase::class);

function p3Evaluate(array $plan, ?array $p2 = null): array
{
    return (new P3ResultValidator)->evaluate(json_encode($plan, JSON_THROW_ON_ERROR), $p2 ?? P3Fixtures::unitP2());
}

test('P3 freezes a traceable comparative plan without changing P1 or P2 or producing writing blocks', function () {
    $p2 = P3Fixtures::unitP2();
    $before = json_encode($p2, JSON_THROW_ON_ERROR);
    $plan = P3Fixtures::model(P3Fixtures::input($p2));
    $result = p3Evaluate($plan, $p2);
    expect($result)->toMatchArray(['frozen' => true, 'ready_for_p4' => true, 'error' => null,
        'semantic_review' => 'required', 'scientific_verification' => 'not_performed'])
        ->and($result['selection_snapshot'])->toBe($plan)
        ->and($result['selection_sha256'])->toBe(hash('sha256', json_encode($plan, JSON_THROW_ON_ERROR)))
        ->and($result['protected_finding_refs'])->toContain('finding:1')
        ->and(json_encode($p2, JSON_THROW_ON_ERROR))->toBe($before)
        ->and(array_key_exists('writing_blocks', $result))->toBeFalse();
    $snapshot = P3Prompt::snapshot();
    expect($snapshot['version'])->toBe('p3-evidence-selection-v1')
        ->and($snapshot['content_hash'])->toBe(hash('sha256', json_encode([P3Prompt::INSTRUCTION, P3Prompt::schema()], JSON_THROW_ON_ERROR)));
});

test('P3 permits no findings and insufficient evidence without inventing a plan', function () {
    $empty = ['p1_results' => [], 'findings' => []];
    $plan = ['finding_decisions' => [], 'fact_decisions' => [], 'axes' => []];
    expect(p3Evaluate($plan, $empty))->toMatchArray(['frozen' => true, 'ready_for_p4' => false,
        'status' => 'insufficient_evidence', 'selected_finding_count' => 0, 'selected_fact_count' => 0]);
    $p2 = P3Fixtures::unitP2();
    $p2['findings'] = [];
    expect(p3Evaluate(P3Fixtures::model(P3Fixtures::input($p2)), $p2)['ready_for_p4'])->toBeTrue();
});

test('P3 requires a justified decision for every source and rejects foreign references', function (string $case) {
    $plan = P3Fixtures::model(P3Fixtures::input(P3Fixtures::unitP2()));
    switch ($case) {
        case 'missing_finding': array_pop($plan['finding_decisions']);
            break;
        case 'missing_fact': array_pop($plan['fact_decisions']);
            break;
        case 'duplicate_finding': $plan['finding_decisions'][] = $plan['finding_decisions'][0];
            break;
        case 'foreign_fact': $plan['fact_decisions'][0]['fact_ref'] = 'foreign';
            break;
        case 'foreign_finding': $plan['finding_decisions'][0]['finding_ref'] = 'foreign';
            break;
    }
    expect(p3Evaluate($plan))->toMatchArray(['error' => 'incomplete_or_foreign_decisions', 'frozen' => false, 'ready_for_p4' => false]);
})->with(['missing_finding', 'missing_fact', 'duplicate_finding', 'foreign_fact', 'foreign_finding']);

test('P3 does not select unsupported facts or invent supportive references', function (string $case) {
    $p2 = P3Fixtures::unitP2();
    $plan = P3Fixtures::model(P3Fixtures::input($p2));
    switch ($case) {
        case 'foreign_support': $plan['finding_decisions'][0]['support_fact_refs'][] = 'foreign';
            break;
        case 'bad_evidence':
            $p2['p1_results'][0]['evidence'][1]['document_id'] = 999;
            break;
        case 'rejected_fact':
            $p2['p1_results'][0]['facts'][1]['assessment'] = 'unverifiable';
            break;
        case 'negative_availability':
            $p2['p1_results'][0]['facts'][1]['accepted_availability'] = 'not_declared';
            break;
    }
    expect(p3Evaluate($plan, $p2))->toMatchArray(['error' => 'invalid_decision_support', 'frozen' => false, 'selection_snapshot' => null]);
})->with(['foreign_support', 'bad_evidence', 'rejected_fact', 'negative_availability']);

test('P3 preserves unresolved contradictions without promoting or dismissing them', function () {
    $p2 = P3Fixtures::unitP2();
    $plan = P3Fixtures::model(P3Fixtures::input($p2));
    expect(p3Evaluate($plan)['protected_finding_refs'])->toContain('finding:1');
    $plan['finding_decisions'][1]['selected'] = true;
    $plan['finding_decisions'][1]['reason_code'] = 'relevant';
    expect(p3Evaluate($plan)['error'])->toBe('unresolved_finding_selected');
    $plan['finding_decisions'][1]['selected'] = false;
    $plan['finding_decisions'][1]['reason_code'] = 'out_of_scope';
    expect(p3Evaluate($plan)['error'])->toBe('contradiction_must_remain_unresolved');
});

test('P3 rejects selective omission of results, methods and limitations', function (string $ref, string $reason) {
    $p2 = P3Fixtures::unitP2();
    $p2['findings'] = [];
    $plan = P3Fixtures::model(P3Fixtures::input($p2));
    foreach ($plan['fact_decisions'] as &$decision) {
        if ($decision['fact_ref'] === $ref) {
            $decision['selected'] = false;
            $decision['reason_code'] = 'out_of_scope';
            $decision['reason'] = 'Se propone excluir este dato del eje.';
        }
    }
    unset($decision);
    expect(p3Evaluate($plan, $p2))->toMatchArray(['error' => $reason, 'frozen' => false, 'ready_for_p4' => false]);
})->with([
    ['fact:20:C06', 'selective_result_omission'],
    ['fact:10:C03', 'result_requires_method_and_limits'],
    ['fact:10:C07', 'result_requires_method_and_limits'],
]);

test('P3 rejects unjustified fact and finding redundancy', function (string $source) {
    $plan = P3Fixtures::model(P3Fixtures::input(P3Fixtures::unitP2()));
    $list = $source === 'fact' ? 'fact_decisions' : 'finding_decisions';
    $index = $source === 'fact' ? 4 : 0;
    $plan[$list][$index]['selected'] = false;
    $plan[$list][$index]['reason_code'] = 'redundant';
    $plan[$list][$index]['redundant_with'] = 'foreign';
    expect(p3Evaluate($plan)['error'])->toBe('unjustified_'.$source.'_redundancy');
})->with(['fact', 'finding']);

test('P3 allows a documented redundant finding with the same basis and selected replacement', function () {
    $p2 = P3Fixtures::unitP2();
    $duplicate = $p2['findings'][0];
    $duplicate['id'] = 'finding:duplicate';
    $duplicate['proposal']['description'] = 'Otra formulación de la misma relación.';
    $p2['findings'][] = $duplicate;
    $plan = P3Fixtures::model(P3Fixtures::input($p2));
    $last = count($plan['finding_decisions']) - 1;
    $plan['finding_decisions'][$last]['selected'] = false;
    $plan['finding_decisions'][$last]['reason_code'] = 'redundant';
    $plan['finding_decisions'][$last]['redundant_with'] = 'finding:0';
    $plan['finding_decisions'][$last]['reason'] = 'La relación usa la misma base, tipo y alcance que la seleccionada; conserva el original excluido.';
    array_pop($plan['axes'][0]['finding_refs']);
    $result = p3Evaluate($plan, $p2);
    expect($result['frozen'])->toBeTrue()->and($result['selected_finding_count'])->toBe(1);
    $p2['findings'][$last]['proposal']['comparison']['status'] = 'not_comparable';
    expect(p3Evaluate($plan, $p2)['error'])->toBe('unjustified_finding_redundancy');
});

test('P3 does not force every article into the plan while recording all decisions', function () {
    $p2 = P3Fixtures::unitP2();
    $unused = $p2['p1_results'][1];
    $unused['document_ref'] = 'document:30';
    foreach ($unused['facts'] as &$fact) {
        $fact['id'] .= ':unused';
        $fact['document_id'] = 30;
        $fact['run_document_id'] = 31;
        $fact['proposal']['document_ref'] = 'document:30';
        $fact['evidence_refs'] = array_map(fn ($ref) => $ref.':unused', $fact['evidence_refs']);
        if ($fact['field_code'] === 'C02') {
            $fact['accepted_value'] = $fact['value'] = 'Objetivo: otro tema.';
        }
    }
    unset($fact);
    foreach ($unused['evidence'] as &$item) {
        $item['id'] .= ':unused';
        $item['document_id'] = 30;
        $item['run_document_id'] = 31;
        if (str_contains($item['id'], 'C02')) {
            $item['fragment'] = 'Objetivo: otro tema.';
        }
    }
    unset($item);
    $p2['p1_results'][] = $unused;
    $plan = P3Fixtures::model(P3Fixtures::input($p2));
    foreach ($plan['fact_decisions'] as &$decision) {
        if (str_ends_with($decision['fact_ref'], ':unused')) {
            $decision['selected'] = false;
            $decision['reason_code'] = 'out_of_scope';
            $decision['reason'] = 'Objetivo distinto del eje comparativo; el dato permanece en P1.';
        }
    }
    unset($decision);
    $plan['axes'][0]['fact_refs'] = array_values(array_filter($plan['axes'][0]['fact_refs'], fn ($ref) => ! str_ends_with($ref, ':unused')));
    $plan['axes'][0]['evidence_refs'] = array_values(array_filter($plan['axes'][0]['evidence_refs'], fn ($ref) => ! str_ends_with($ref, ':unused')));
    $result = p3Evaluate($plan, $p2);
    expect($result['frozen'])->toBeTrue()->and($result['document_coverage']['document:30'])->toBe('considered_not_planned');
});

test('P3 rejects invalid, incomplete and redundant thematic axes', function (string $case, string $error) {
    $plan = P3Fixtures::model(P3Fixtures::input(P3Fixtures::unitP2()));
    switch ($case) {
        case 'foreign_fact': $plan['axes'][0]['fact_refs'][] = 'foreign';
            break;
        case 'unselected_finding': $plan['axes'][0]['finding_refs'][] = 'finding:1';
            break;
        case 'extra_citation': $plan['axes'][0]['evidence_refs'][] = 'foreign';
            break;
        case 'missing_citation': array_pop($plan['axes'][0]['evidence_refs']);
            break;
        case 'duplicate_axis': $plan['axes'][] = $plan['axes'][0];
            break;
        case 'redundant_axis':
            $plan['axes'][] = array_replace($plan['axes'][0], ['axis_ref' => 'duplicate', 'title' => 'Otro título']);
            break;
        case 'unassigned':
            $plan['axes'][0]['fact_refs'] = array_values(array_diff($plan['axes'][0]['fact_refs'], ['fact:10:C09']));
            $plan['axes'][0]['evidence_refs'] = array_values(array_diff($plan['axes'][0]['evidence_refs'], ['evidence:10:C09']));
            break;
    }
    expect(p3Evaluate($plan))->toMatchArray(['error' => $error, 'frozen' => false, 'ready_for_p4' => false]);
})->with([
    ['foreign_fact', 'axis_uses_unselected_or_foreign_source'], ['unselected_finding', 'axis_uses_unselected_or_foreign_source'],
    ['extra_citation', 'axis_evidence_mismatch'], ['missing_citation', 'axis_evidence_mismatch'],
    ['duplicate_axis', 'duplicate_axis_ref'], ['redundant_axis', 'redundant_axis'], ['unassigned', 'selected_source_not_planned'],
]);

test('P3 refuses unjustified exclusions and attempts to add final prose', function (string $case) {
    $plan = P3Fixtures::model(P3Fixtures::input(P3Fixtures::unitP2()));
    switch ($case) {
        case 'empty_reason': $plan['fact_decisions'][0]['reason'] = ' ';
            break;
        case 'no_reason': unset($plan['fact_decisions'][0]['reason']);
            break;
        case 'wrong_boolean': $plan['fact_decisions'][0]['selected'] = 'false';
            break;
        case 'wrong_code': $plan['fact_decisions'][0]['reason_code'] = 'because';
            break;
        case 'no_uncertainty': $plan['axes'][0]['uncertainty_note'] = '';
            break;
        case 'final_prose': $plan['axes'][0]['content'] = 'Síntesis final';
            break;
        case 'duplicate_support': $plan['fact_decisions'][0]['support_fact_refs'][] = $plan['fact_decisions'][0]['support_fact_refs'][0];
            break;
    }
    expect(p3Evaluate($plan))->toMatchArray(['error' => 'invalid_plan_schema', 'frozen' => false, 'selection_snapshot' => null]);
})->with(['empty_reason', 'no_reason', 'wrong_boolean', 'wrong_code', 'no_uncertainty', 'final_prose', 'duplicate_support']);

test('P3 strictly distinguishes JSON objects and lists and rejects malformed output', function (string $json) {
    expect((new P3ResultValidator)->evaluate($json, ['p1_results' => [], 'findings' => []])['frozen'])->toBeFalse();
})->with(['{broken', '[]', '{}', 'null',
    '{"finding_decisions":{},"fact_decisions":[],"axes":[]}',
    '{"finding_decisions":[],"fact_decisions":[],"axes":{}}',
]);

test('P3 records insufficient nonempty inputs without authorizing writing', function () {
    $p2 = P3Fixtures::unitP2();
    $plan = P3Fixtures::model(P3Fixtures::input($p2));
    foreach ($plan['fact_decisions'] as &$decision) {
        $decision['selected'] = false;
        $decision['reason_code'] = 'insufficient';
        $decision['reason'] = 'El respaldo literal no basta para el propósito comparativo propuesto; se conserva la fuente para revisión.';
    }
    unset($decision);
    foreach ($plan['finding_decisions'] as &$decision) {
        $decision['selected'] = false;
        $decision['reason_code'] = 'unresolved';
    }
    unset($decision);
    $plan['axes'] = [];
    $result = p3Evaluate($plan);
    expect($result)->toMatchArray(['frozen' => true, 'ready_for_p4' => false, 'status' => 'insufficient_evidence'])
        ->and($result['protected_finding_refs'])->toContain('finding:1');
});

test('P3 rejects a single-article axis as insufficient comparative planning', function () {
    $p2 = P3Fixtures::unitP2();
    $p2['p1_results'] = [$p2['p1_results'][0]];
    $p2['findings'] = [];
    $plan = P3Fixtures::model(P3Fixtures::input($p2));
    expect(p3Evaluate($plan, $p2))->toMatchArray(['error' => 'axis_requires_comparative_sources', 'ready_for_p4' => false]);
});
