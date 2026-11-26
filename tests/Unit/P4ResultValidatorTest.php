<?php

use App\Services\Writing\P4Prompt;
use App\Services\Writing\P4ResultValidator;
use Tests\Support\P4Fixtures;
use Tests\TestCase;

pest()->extend(TestCase::class);

function p4Scope(): array
{
    return (new P4ResultValidator)->project(P4Fixtures::unitP3());
}

function p4Evaluate(array $blocks, ?array $scope = null): array
{
    return (new P4ResultValidator)->evaluate(json_encode($blocks, JSON_THROW_ON_ERROR), $scope ?? p4Scope());
}

test('P4 projects selected evidence without exposing excluded values or promoting pending contradictions', function () {
    $p3 = P4Fixtures::unitP3();
    $before = json_encode($p3, JSON_THROW_ON_ERROR);
    $scope = (new P4ResultValidator)->project($p3);
    expect(array_column($scope['facts'], 'id'))->not->toContain('fact:10:C02')
        ->and(array_column($scope['citations'], 'id'))->not->toContain('evidence:10:C02')
        ->and($scope['protected_context'][1]['type'])->toBe('contradiction')
        ->and($scope['protected_context'][1]['selected_as_finding'])->toBeFalse()
        ->and(json_encode($p3, JSON_THROW_ON_ERROR))->toBe($before);
    expect(array_key_exists('p1_results', $scope))->toBeFalse();
});

test('P4 yields integrated linked blocks but leaves semantic and scientific checks pending', function () {
    $scope = p4Scope();
    $blocks = P4Fixtures::model($scope);
    $result = p4Evaluate($blocks, $scope);
    expect($result)->toMatchArray(['technical_valid' => true, 'error' => null,
        'status' => 'draft_needs_semantic_review', 'scientifically_approved' => false,
        'scientific_verification' => 'not_performed', 'semantic_review' => 'required'])
        ->and($result['writing_blocks'])->toBe($blocks)
        ->and($result['semantic_checks_pending'])->toContain('actual_cross_study_integration', 'result_attribution_and_direction')
        ->and(array_key_exists('claims', $result))->toBeFalse()
        ->and(array_key_exists('usage_matches', $result))->toBeFalse();
    $snapshot = P4Prompt::snapshot();
    expect($snapshot['version'])->toBe('p4-integrated-synthesis-v1')
        ->and($snapshot['content_hash'])->toBe(hash('sha256', json_encode([P4Prompt::INSTRUCTION, P4Prompt::schema()], JSON_THROW_ON_ERROR)));
});

test('P4 rejects excluded evidence, unknown references and discordant quantities', function (string $case, string $error) {
    $scope = p4Scope();
    $blocks = P4Fixtures::model($scope);
    switch ($case) {
        case 'excluded_fact': $blocks[0]['source_fact_refs'][] = 'fact:10:C02';
            break;
        case 'excluded_evidence': $blocks[0]['citation_refs'][] = 'evidence:10:C02';
            break;
        case 'foreign_finding': $blocks[0]['related_finding_refs'][] = 'foreign';
            break;
        case 'foreign_context': $blocks[0]['context_refs'][] = 'foreign';
            break;
        case 'foreign_axis': $blocks[0]['axis_refs'] = ['foreign'];
            break;
        case 'no_axis': $blocks[0]['axis_refs'] = [];
            break;
        case 'wrong_document': $blocks[0]['related_document_refs'][] = 'document:999';
            break;
        case 'missing_citation': array_pop($blocks[0]['citation_refs']);
            break;
        case 'invented_label': $blocks[0]['content'] .= ' [D99]';
            break;
        case 'missing_label': $blocks[0]['content'] = str_replace('[D1]', '', $blocks[0]['content']);
            break;
        case 'invented_result': $blocks[0]['content'] .= ' Mejora de 999999 puntos.';
            break;
        case 'repeated_paragraph':
            $blocks[] = array_replace($blocks[0], ['position' => count($blocks) + 1]);
            break;
        case 'wrong_order': $blocks[0]['position'] = 2;
            break;
    }
    $result = p4Evaluate($blocks, $scope);
    expect($result)->toMatchArray(['technical_valid' => false, 'error' => $error, 'writing_blocks' => [], 'scientifically_approved' => false])
        ->and($result['proposal'])->toBe($blocks);
})->with([
    ['excluded_fact', 'excluded_or_foreign_source'], ['excluded_evidence', 'excluded_or_foreign_source'],
    ['foreign_finding', 'excluded_or_foreign_source'], ['foreign_context', 'excluded_or_foreign_source'],
    ['foreign_axis', 'foreign_or_missing_axis'], ['no_axis', 'foreign_or_missing_axis'],
    ['wrong_document', 'citation_or_document_mismatch'], ['missing_citation', 'citation_or_document_mismatch'],
    ['invented_label', 'citation_label_mismatch'], ['missing_label', 'citation_label_mismatch'],
    ['invented_result', 'unsupported_quantity'], ['repeated_paragraph', 'duplicate_paragraph'], ['wrong_order', 'invalid_block_order'],
]);

test('P4 detects absent opposition links but does not pretend to certify the prose treatment', function () {
    $scope = p4Scope();
    $blocks = P4Fixtures::model($scope);
    $blocks[0]['context_refs'] = [];
    expect(p4Evaluate($blocks, $scope)['error'])->toBe('protected_opposition_not_represented');
    $blocks = P4Fixtures::model($scope);
    $blocks[0]['content'] = 'La literatura demuestra eficacia universal y retención prolongada. [D1] [D2]';
    $result = p4Evaluate($blocks, $scope);
    expect($result['technical_valid'])->toBeTrue()->and($result['scientifically_approved'])->toBeFalse()
        ->and($result['semantic_checks_pending'])->toContain('relevant_opposition_and_limits_coverage', 'scientific_scope_and_generalization');
});

test('P4 distinguishes declared and inferred gaps without inventing a new gap', function (string $case) {
    $scope = p4Scope();
    $blocks = P4Fixtures::model($scope);
    $last = count($blocks) - 1;
    switch ($case) {
        case 'switched_origin':
            $blocks[$last]['gap_origins'][0]['origin'] = 'inferred';
            break;
        case 'unjustified_gap':
            $blocks[$last]['gap_origins'][] = ['finding_ref' => 'invented', 'origin' => 'inferred'];
            break;
        case 'missing_origin': $blocks[$last]['gap_origins'] = [];
            break;
        case 'duplicate_origin': $blocks[$last]['gap_origins'][] = $blocks[$last]['gap_origins'][0];
            break;
    }
    expect(p4Evaluate($blocks, $scope)['error'])->toBe($case === 'duplicate_origin' ? 'duplicate_gap_origin' : 'unjustified_or_misattributed_gap');
})->with(['switched_origin', 'unjustified_gap', 'missing_origin', 'duplicate_origin']);

test('P4 refuses a sequence of individual article blocks without a cross-document block', function () {
    $scope = p4Scope();
    $blocks = [];
    foreach ($scope['documents'] as $doc) {
        $single = $scope;
        $single['facts'] = array_values(array_filter($scope['facts'], fn ($fact) => $fact['document_ref'] === $doc['document_ref']));
        $blocks[] = P4Fixtures::block($single, count($blocks) + 1, 'Descripción individual del estudio.', ['C03', 'C07']);
    }
    expect(p4Evaluate($blocks, $scope))->toMatchArray(['error' => 'no_cross_document_block', 'scientifically_approved' => false]);
});

test('P4 permits one or seven integrated paragraphs and has no arbitrary word threshold', function () {
    $scope = p4Scope();
    $mandatory = array_column(array_values(array_filter($scope['protected_context'], fn ($item) => $item['mandatory'])), 'id');
    $one = P4Fixtures::block($scope, 1, 'La comparación requiere cautela.', ['C03', 'C07'], [], $mandatory);
    expect(p4Evaluate([$one], $scope)['technical_valid'])->toBeTrue();
    $many = [];
    foreach (range('a', 'g') as $letter) {
        $many[] = P4Fixtures::block($scope, count($many) + 1, 'Eje '.$letter.': comparación contextual.', ['C03', 'C07'], [], $mandatory);
    }
    expect(p4Evaluate($many, $scope)['technical_valid'])->toBeTrue();
    $one['content'] = str_repeat('La interpretación exige cautela. ', 2500).' [D1] [D2]';
    $result = p4Evaluate([$one], $scope);
    expect($result['technical_valid'])->toBeTrue()->and($result['semantic_review'])->toBe('required');
});

test('P4 checks numeric magnitudes but does not certify attribution signs or units', function () {
    $scope = p4Scope();
    $blocks = P4Fixtures::model($scope);
    $blocks[0]['content'] = 'Mejora de 18.0 puntos. [D1] [D2]';
    expect(p4Evaluate($blocks, $scope)['technical_valid'])->toBeTrue();
    $blocks[0]['content'] = 'El efecto es -18 por ciento. [D1] [D2]';
    $result = p4Evaluate($blocks, $scope);
    expect($result['scientifically_approved'])->toBeFalse()
        ->and($result['semantic_checks_pending'])->toContain('result_attribution_and_direction', 'citation_entailment');
});

test('P4 rejects structurally invalid blocks atomically', function (string $case) {
    $blocks = P4Fixtures::model(p4Scope());
    switch ($case) {
        case 'extra_property': $blocks[0]['claim_text'] = 'No es P6';
            break;
        case 'missing_property': unset($blocks[0]['citation_refs']);
            break;
        case 'wrong_type': $blocks[0]['block_type'] = 'article_summary';
            break;
        case 'wrong_position_type': $blocks[0]['position'] = '1';
            break;
        case 'empty_content': $blocks[0]['content'] = '';
            break;
        case 'duplicate_ref': $blocks[0]['citation_refs'][] = $blocks[0]['citation_refs'][0];
            break;
        case 'wrong_gap_origin': $blocks[2]['gap_origins'][0]['origin'] = 'confirmed';
            break;
    }
    expect(p4Evaluate($blocks))->toMatchArray(['error' => 'invalid_block_schema', 'writing_blocks' => [], 'scientifically_approved' => false]);
})->with(['extra_property', 'missing_property', 'wrong_type', 'wrong_position_type', 'empty_content', 'duplicate_ref', 'wrong_gap_origin']);

test('P4 rejects invalid roots empty responses and object-for-list substitutions', function (string $json) {
    expect((new P4ResultValidator)->evaluate($json, p4Scope())['technical_valid'])->toBeFalse();
})->with(['{broken', '{}', '[]', 'null', '[{}]']);

test('P4 permits an optional thematic heading without scientific source claims', function () {
    $scope = p4Scope();
    $blocks = P4Fixtures::model($scope);
    $heading = ['block_type' => 'heading', 'position' => 1, 'content' => 'Contrastes y límites',
        'related_document_refs' => [], 'related_finding_refs' => [], 'citation_refs' => [],
        'axis_refs' => array_column($scope['axes'], 'id'), 'source_fact_refs' => [], 'context_refs' => [], 'gap_origins' => []];
    foreach ($blocks as &$block) {
        $block['position']++;
    }
    unset($block);
    expect(p4Evaluate([$heading, ...$blocks], $scope)['technical_valid'])->toBeTrue();
    $blocks[0]['citation_refs'] = (object) [];
    expect(p4Evaluate([$heading, ...$blocks], $scope)['error'])->toBe('invalid_block_schema');
});
