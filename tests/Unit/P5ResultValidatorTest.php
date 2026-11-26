<?php

use App\Services\Utilization\P5Prompt;
use App\Services\Utilization\P5ResultValidator;
use Tests\Support\P5Fixtures;
use Tests\TestCase;

pest()->extend(TestCase::class);

function p5Scope(): array
{
    return (new P5ResultValidator)->project(P5Fixtures::unitP4());
}

function p5Rows(array $scope): array
{
    return array_map(fn ($source) => P5Fixtures::row($source['source_ref'], $source['source_type']), $scope['sources']);
}

function p5Evaluate(array $rows, ?array $scope = null): array
{
    return (new P5ResultValidator)->evaluate(json_encode($rows, JSON_THROW_ON_ERROR), $scope ?? p5Scope());
}

test('P5 retains selected and unselected sources and protected context without rewriting P1 P4', function () {
    $p4 = P5Fixtures::unitP4();
    $before = json_encode($p4, JSON_THROW_ON_ERROR);
    $scope = (new P5ResultValidator)->project($p4);
    expect($scope['writing_blocks'])->toBe($p4['writing_blocks'])
        ->and($scope['protected_context'])->toBe($p4['writing_scope']['protected_context'])
        ->and(array_column($scope['sources'], 'selected'))->toContain(true, false)
        ->and(array_column($scope['sources'], 'protected'))->toContain(true)
        ->and(json_encode($p4, JSON_THROW_ON_ERROR))->toBe($before);
    $snapshot = P5Prompt::snapshot();
    expect($snapshot['version'])->toBe('p5-evidence-utilization-v1')
        ->and($snapshot['content_hash'])->toBe(hash('sha256', json_encode([P5Prompt::INSTRUCTION, P5Prompt::schema()], JSON_THROW_ON_ERROR)));
});

test('P5 accepts partial paraphrased use with a real passage and independent expected states', function () {
    $scope = p5Scope();
    $rows = p5Rows($scope);
    $index = array_search('fact:10:C06', array_column($rows, 'source_ref'), true);
    $rows[$index] = P5Fixtures::row('fact:10:C06', 'fact', 'used', 'block:0', 'muestran convergencia de dirección sin demostrar equivalencia de magnitudes.');
    $result = p5Evaluate($rows, $scope);
    expect($result['technical_valid'])->toBeTrue()->and($result['scientifically_approved'])->toBeFalse()
        ->and($result['usage_matches'][$index]['usage_status'])->toBe('used')
        ->and($result['usage_matches'][$index]['localization_verified'])->toBeTrue()
        ->and($result['semantic_checks_pending'])->toContain('source_to_text_entailment', 'partial_usage_and_omissions');
    // This deliberately weak semantic attribution passes localization, never scientific review.
    expect($result['semantic_review'])->toBe('required');
});

test('P5 retains selected omissions and unselected protected uses as annotations rather than changing selection', function () {
    $scope = p5Scope();
    $rows = p5Rows($scope);
    $index = array_search('finding:1', array_column($rows, 'source_ref'), true);
    $rows[$index] = P5Fixtures::row('finding:1', 'finding', 'ambiguous', 'block:0', $scope['writing_blocks'][0]['content']);
    $result = p5Evaluate($rows, $scope);
    expect($result['technical_valid'])->toBeTrue()
        ->and($result['usage_matches'][$index])->toMatchArray(['selected' => false, 'protected' => true, 'usage_status' => 'ambiguous'])
        ->and(array_column($result['warnings'], 'code'))->toContain('unselected_usage_proposed', 'selected_source_not_used', 'protected_source_not_used');
});

test('P5 accepts unidentifiable support as ambiguous without manufacturing a quote', function () {
    $scope = p5Scope();
    $rows = p5Rows($scope);
    $rows[0] = P5Fixtures::row($rows[0]['source_ref'], 'fact', 'ambiguous');
    $result = p5Evaluate($rows, $scope);
    expect($result['technical_valid'])->toBeTrue()->and($result['usage_matches'][0]['matched_text'])->toBeNull()
        ->and($result['usage_matches'][0]['localization_verified'])->toBeFalse()
        ->and($result['source_usage'][0]['usage_status'])->toBe('ambiguous');
});

test('P5 supports several passages and preserves unresolved partial usage', function () {
    $scope = p5Scope();
    $rows = p5Rows($scope);
    $ref = $rows[0]['source_ref'];
    $rows[0] = P5Fixtures::row($ref, 'fact', 'used', 'block:0', $scope['writing_blocks'][0]['content']);
    $rows[] = P5Fixtures::row($ref, 'fact', 'ambiguous', 'block:1', $scope['writing_blocks'][1]['content']);
    $result = p5Evaluate($rows, $scope);
    expect($result['technical_valid'])->toBeTrue()->and($result['source_usage'][0]['usage_status'])->toBe('ambiguous');
});

test('P5 normalizes only whitespace while retaining punctuation case signs and negation', function () {
    $scope = p5Scope();
    $scope['writing_blocks'][0]['content'] = "No demuestra\u{00A0}superioridad.\nReducción de -3 puntos.";
    $rows = p5Rows($scope);
    $rows[0] = P5Fixtures::row($rows[0]['source_ref'], 'fact', 'used', 'block:0', 'No demuestra superioridad. Reducción de -3 puntos.');
    expect(p5Evaluate($rows, $scope)['technical_valid'])->toBeTrue();
    foreach (['no demuestra superioridad.', 'demuestra superioridad!', 'Reduccion de -3 puntos.', 'Reducción de 3 puntos.'] as $text) {
        $rows[0]['matched_text'] = $text;
        expect(p5Evaluate($rows, $scope)['error'])->toBe('unlocatable_match');
    }
});

test('P5 rejects invalid references coverage and incompatible decisions', function (string $case, string $error) {
    $scope = p5Scope();
    $rows = p5Rows($scope);
    switch ($case) {
        case 'unknown_source': $rows[0]['source_ref'] = 'foreign';
            break;
        case 'wrong_type': $rows[0]['source_type'] = 'finding';
            break;
        case 'missing': array_pop($rows);
            break;
        case 'duplicate': $rows[] = $rows[0];
            break;
        case 'conflicting': $rows[] = P5Fixtures::row($rows[0]['source_ref'], 'fact', 'ambiguous');
            break;
        case 'unknown_block': $rows[0] = P5Fixtures::row($rows[0]['source_ref'], 'fact', 'used', 'foreign', 'text');
            break;
        case 'invented_quote': $rows[0] = P5Fixtures::row($rows[0]['source_ref'], 'fact', 'used', 'block:0', 'Texto inventado.');
            break;
        case 'no_location': $rows[0]['usage_status'] = 'used';
            break;
        case 'unpaired': $rows[0]['matched_text'] = 'texto';
            break;
        case 'not_used_location': $rows[0]['block_ref'] = 'block:0';
            $rows[0]['matched_text'] = 'texto';
            break;
        case 'no_explanation': $rows[0]['explanation'] = null;
            break;
        case 'heading': $scope['writing_blocks'][0]['block_type'] = 'heading';
            $rows[0] = P5Fixtures::row($rows[0]['source_ref'], 'fact', 'used', 'block:0', $scope['writing_blocks'][0]['content']);
            break;
        case 'extra': $rows[0]['score'] = 100;
            break;
        case 'bad_status': $rows[0]['usage_status'] = 'verified';
            break;
        case 'blank': $rows[0]['source_ref'] = ' ';
            break;
        case 'empty_quote': $rows[0] = P5Fixtures::row($rows[0]['source_ref'], 'fact', 'used', 'block:0', "\u{00A0}");
            break;
    }
    $result = p5Evaluate($rows, $scope);
    expect($result['error'])->toBe($error)->and($result['technical_valid'])->toBeFalse()
        ->and($result['usage_matches'])->toBe([])->and($result['source_usage'])->toBe([]);
})->with([
    ['unknown_source', 'unknown_or_mistyped_source'], ['wrong_type', 'unknown_or_mistyped_source'],
    ['missing', 'missing_source_decisions'], ['duplicate', 'duplicate_match'],
    ['conflicting', 'conflicting_source_decisions'], ['unknown_block', 'unknown_block'],
    ['invented_quote', 'unlocatable_match'], ['no_location', 'inconsistent_usage_location'],
    ['unpaired', 'inconsistent_usage_location'], ['not_used_location', 'inconsistent_usage_location'],
    ['no_explanation', 'inconsistent_usage_location'], ['heading', 'unlocatable_match'],
    ['extra', 'invalid_match_schema'], ['bad_status', 'invalid_match_schema'],
    ['blank', 'invalid_match_schema'], ['empty_quote', 'invalid_match_schema'],
]);

test('P5 rejects malformed structured outputs', function (string $json, string $error) {
    expect((new P5ResultValidator)->evaluate($json, p5Scope())['error'])->toBe($error);
})->with([['{broken', 'invalid_json'], ['{}', 'invalid_match_list'], ['null', 'invalid_match_list'],
    ['[]', 'missing_source_decisions'], ['[[]]', 'invalid_match_schema'], ['[null]', 'invalid_match_schema']]);

test('P5 accepts empty inventories without fabricating records', function () {
    $scope = ['sources' => [], 'writing_blocks' => []];
    $result = (new P5ResultValidator)->evaluate('[]', $scope);
    expect($result['technical_valid'])->toBeTrue()->and($result['usage_matches'])->toBe([]);
});
test('P5 audits unknown and unselected writing references independently from proposed matches', function () {
    $p4 = P5Fixtures::unitP4();
    $p4['writing_blocks'][0]['source_fact_refs'][] = 'fact:10:C02';
    $p4['writing_blocks'][0]['source_fact_refs'][] = 'nonexistent';
    $p4['writing_blocks'][0]['citation_refs'][] = 'foreign-evidence';
    $scope = (new P5ResultValidator)->project($p4);
    $issues = $scope['writing_reference_issues'];
    expect(array_column($issues, 'reference'))->toContain('fact:10:C02', 'nonexistent', 'foreign-evidence')
        ->and(array_column($issues, 'code'))->toContain('unknown_writing_reference', 'unselected_writing_reference')
        ->and($p4['writing_blocks'][0]['source_fact_refs'])->toContain('nonexistent');
    expect(array_column(p5Evaluate(p5Rows($scope), $scope)['warnings'], 'code'))->toContain('unknown_writing_reference');
});

test('P5 can annotate an independently specified factual result without requiring full source repetition', function () {
    $scope = p5Scope();
    $scope['writing_blocks'][0]['content'] = 'En este estudio se observó una mejora de 18 puntos, con limitaciones.';
    $rows = p5Rows($scope);
    $index = array_search('fact:10:C06', array_column($rows, 'source_ref'), true);
    $rows[$index] = P5Fixtures::row('fact:10:C06', 'fact', 'used', 'block:0', 'se observó una mejora de 18 puntos');
    $result = p5Evaluate($rows, $scope);
    expect($result['technical_valid'])->toBeTrue()->and($result['usage_matches'][$index]['matched_text'])->toBe('se observó una mejora de 18 puntos')
        ->and($result['usage_matches'][$index]['selected'])->toBeTrue();
});
test('P5 records a proposed unselected use without retroactive selection or scientific promotion', function () {
    $scope = p5Scope();
    $scope['writing_blocks'][0]['content'] = 'El objetivo descrito permite contextualizar esta comparación.';
    $rows = p5Rows($scope);
    $index = array_search('fact:10:C02', array_column($rows, 'source_ref'), true);
    $rows[$index] = P5Fixtures::row('fact:10:C02', 'fact', 'used', 'block:0', 'El objetivo descrito');
    $result = p5Evaluate($rows, $scope);
    expect($result['technical_valid'])->toBeTrue()
        ->and($result['usage_matches'][$index])->toMatchArray(['selected' => false, 'usage_status' => 'used'])
        ->and(array_column($result['warnings'], 'code'))->toContain('unselected_usage_proposed')
        ->and($result['scientifically_approved'])->toBeFalse();
});

test('P5 annotates a selected comparative finding expressed by paraphrase', function () {
    $scope = p5Scope();
    $scope['writing_blocks'][0]['content'] = 'Los estudios comparten el diseño descrito, sin demostrar equivalencia de efectos.';
    $rows = p5Rows($scope);
    $index = array_search('finding:0', array_column($rows, 'source_ref'), true);
    $rows[$index] = P5Fixtures::row('finding:0', 'finding', 'used', 'block:0', 'Los estudios comparten el diseño descrito');
    $result = p5Evaluate($rows, $scope);
    expect($result['technical_valid'])->toBeTrue()
        ->and($result['usage_matches'][$index])->toMatchArray(['source_type' => 'finding', 'selected' => true,
            'usage_status' => 'used', 'localization_verified' => true])
        ->and($result['scientifically_approved'])->toBeFalse();
});
