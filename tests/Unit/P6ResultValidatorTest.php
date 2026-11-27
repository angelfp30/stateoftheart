<?php

use App\Services\Claims\P6Prompt;
use App\Services\Claims\P6ResultValidator;
use Tests\Support\P6Fixtures;
use Tests\TestCase;

pest()->extend(TestCase::class);

function p6Scope(string $content = 'El estudio reporta una mejora de 18 puntos.'): array
{
    $scope = (new P6ResultValidator)->project(P6Fixtures::unitP5());
    $scope['writing_blocks'] = [['id' => 'block:0', 'block_type' => 'paragraph', 'content' => $content]];

    return $scope;
}

function p6Evaluate(array $rows, ?array $scope = null): array
{
    return (new P6ResultValidator)->evaluate(json_encode($rows, JSON_THROW_ON_ERROR), $scope ?? p6Scope());
}

test('P6 projects original provenance and preserves the exact P1 P5 package', function () {
    $p5 = P6Fixtures::unitP5();
    $before = json_encode($p5, JSON_THROW_ON_ERROR);
    $scope = (new P6ResultValidator)->project($p5);
    expect($scope['writing_blocks'])->toBe($p5['p4_result']['writing_blocks'])
        ->and($scope['p5_usage_matches'])->toBe($p5['usage_matches'])
        ->and($scope['evidence'][0])->toMatchArray(['document_ref' => 'document:10', 'page_nullable' => 2,
            'reference_valid' => true, 'fragment_located' => true, 'verified_local_pages' => [2]])
        ->and(json_encode($p5, JSON_THROW_ON_ERROR))->toBe($before);
    $prompt = P6Prompt::snapshot();
    expect($prompt['version'])->toBe('p6-scientific-claims-traceability-v1')
        ->and($prompt['content_hash'])->toBe(hash('sha256', json_encode([P6Prompt::INSTRUCTION, P6Prompt::schema()], JSON_THROW_ON_ERROR)));
});

test('P6 links an independently specified atomic result without declaring scientific truth', function () {
    $row = P6Fixtures::row('El estudio reporta una mejora de 18 puntos.', refs: ['evidence:10:C06'], status: 'sufficient');
    $result = p6Evaluate([$row]);
    expect($result['technical_valid'])->toBeTrue()->and($result['claims'][0]['evidence_status'])->toBe('sufficient')
        ->and($result['claims'][0]['evidence_status_is_proposal'])->toBeTrue()
        ->and($result['claims'][0]['evidence_links'][0]['fragment'])->toBe('Resultado: mejora de 18 puntos.')
        ->and($result['claims'][0]['evidence_links'][0]['page_nullable'])->toBe(2)
        ->and($result['coverage'][0]['status'])->toBe('text_spans_covered')
        ->and($result['coverage'][0]['semantic_coverage'])->toBe('not_verified')
        ->and($result['scientifically_approved'])->toBeFalse()
        ->and(array_key_exists('hallucination_rate', $result))->toBeFalse();
});

test('P6 retains every proposed support category as semantic rather than deterministic assessment', function (string $status) {
    $row = P6Fixtures::row('El estudio reporta una mejora de 18 puntos.', refs: ['evidence:10:C06'], status: $status);
    $result = p6Evaluate([$row]);
    expect($result['technical_valid'])->toBeTrue()->and($result['claims'][0]['evidence_status'])->toBe($status)
        ->and($result['claims'][0]['scientific_verification'])->toBe('not_performed')
        ->and($result['semantic_review'])->toBe('required');
})->with(['sufficient', 'partial', 'ambiguous', 'absent', 'contradictory']);

test('P6 preserves uncited new claims with no support instead of declaring hallucination', function () {
    $text = 'La intervención mejora la retención futura.';
    $result = p6Evaluate([P6Fixtures::row($text)], p6Scope($text));
    expect($result['technical_valid'])->toBeTrue()->and($result['claims'])->toHaveCount(1)
        ->and($result['claims'][0]['evidence_links'])->toBe([])
        ->and($result['claims'][0]['evidence_status'])->toBe('absent')
        ->and(array_column($result['claims'][0]['warnings'], 'code'))->toContain('no_identifiable_candidate_support')
        ->and(array_key_exists('is_hallucination', $result['claims'][0]))->toBeFalse();
});

test('P6 retains claims with invalid candidate references without manufacturing links', function () {
    $row = P6Fixtures::row('El estudio reporta una mejora de 18 puntos.', refs: ['unknown'], status: 'sufficient', findings: ['foreign-finding']);
    $result = p6Evaluate([$row]);
    expect($result['technical_valid'])->toBeFalse()->and($result['error'])->toBe('invalid_candidate_references')
        ->and($result['claims'])->toHaveCount(1)->and($result['claims'][0]['candidate_evidence_refs'])->toBe(['unknown'])
        ->and($result['claims'][0]['evidence_links'])->toBe([])
        ->and(array_column($result['claims'][0]['reference_errors'], 'code'))->toBe(['unknown_or_foreign_evidence', 'unknown_finding'])
        ->and($result['claims'][0]['evidence_status'])->toBe('sufficient');
});

test('P6 flags attribution and unknown labels independently from model support status', function () {
    foreach (['[D1]' => 'citation_candidate_document_mismatch', '[D99]' => 'unknown_citation_label'] as $label => $code) {
        $text = 'El estudio '.$label.' reporta una mejora de 18 puntos.';
        $result = p6Evaluate([P6Fixtures::row($text, refs: ['evidence:20:C06'], status: 'sufficient')], p6Scope($text));
        expect(array_column($result['claims'][0]['warnings'], 'code'))->toContain($code)
            ->and($result['scientifically_approved'])->toBeFalse();
    }
});

test('P6 flags lexical numeric discordance preserving signs and scientific uncertainty', function () {
    foreach (['99', '-18'] as $number) {
        $text = 'El estudio reporta '.$number.' puntos.';
        $result = p6Evaluate([P6Fixtures::row($text, refs: ['evidence:10:C06'], status: 'sufficient')], p6Scope($text));
        expect(array_column($result['claims'][0]['warnings'], 'code'))->toContain('numeric_token_not_in_candidates')
            ->and($result['claims'][0]['evidence_status'])->toBe('sufficient');
    }
});

test('P6 marks potential generalization for review without confirming an error', function () {
    $text = 'Todos los estudios demuestran eficacia universal.';
    $result = p6Evaluate([P6Fixtures::row($text)], p6Scope($text));
    expect(array_column($result['claims'][0]['warnings'], 'code'))->toContain('scope_wording_requires_semantic_review')
        ->and($result['claims'][0]['evidence_status'])->toBe('absent');
});

test('P6 preserves protected opposition without retroactive selection', function () {
    $row = P6Fixtures::row('El estudio reporta una mejora de 18 puntos.', refs: ['evidence:10:C06'], status: 'partial', findings: ['finding:1']);
    $result = p6Evaluate([$row]);
    expect(array_column($result['claims'][0]['warnings'], 'code'))->toContain('unselected_finding_not_promoted')
        ->and($result['claims'][0]['related_finding_refs'])->toBe(['finding:1']);
});

test('P6 never invents provider pages even when a fragment is locally located', function () {
    foreach (['missing', 'discordant', 'foreign'] as $case) {
        $p5 = P6Fixtures::unitP5();
        $item = &$p5['p4_result']['p3_result']['p2_result']['p1_results'][0]['evidence'][0];
        if ($case === 'missing') {
            $item['page_nullable'] = null;
            $item['comparison'] = ['status' => 'located_page_unavailable', 'local_pages' => [2]];
        } elseif ($case === 'discordant') {
            $item['page_nullable'] = 99;
            $item['comparison'] = ['status' => 'page_discordant', 'local_pages' => [2]];
        } else {
            $item['document_id'] = 999;
        }
        unset($item);
        $scope = (new P6ResultValidator)->project($p5);
        expect($scope['evidence'][0]['page_nullable'])->toBeNull();
        if ($case === 'missing') {
            expect($scope['evidence'][0]['verified_local_pages'])->toBe([2]);
        } elseif ($case === 'foreign') {
            expect($scope['evidence'][0]['reference_valid'])->toBeFalse();
        }
    }
});

test('P6 keeps incomplete location warnings and refuses foreign evidence provenance', function () {
    $scope = p6Scope();
    $scope['evidence'][0]['page_nullable'] = null;
    $scope['evidence'][0]['fragment_located'] = false;
    $ref = $scope['evidence'][0]['id'];
    $row = P6Fixtures::row($scope['writing_blocks'][0]['content'], refs: [$ref], status: 'partial');
    expect(array_column(p6Evaluate([$row], $scope)['claims'][0]['warnings'], 'code'))->toContain('fragment_or_provider_page_unverified');
    $scope['evidence'][0]['reference_valid'] = false;
    $result = p6Evaluate([$row], $scope);
    expect($result['error'])->toBe('invalid_candidate_references')->and($result['claims'][0]['evidence_links'])->toBe([]);
});

test('P6 exposes uncovered segments even in blocks with linked claims', function () {
    $scope = p6Scope('Primera proposición. Segunda proposición sin cita.');
    $rows = [P6Fixtures::row('Primera proposición.')];
    $result = p6Evaluate($rows, $scope);
    expect($result['coverage'][0]['status'])->toBe('uncovered_text')
        ->and(implode('', $result['coverage'][0]['uncovered_segments']))->toContain('Segunda proposición sin cita.');
    $rows[] = P6Fixtures::row('Segunda proposición sin cita.');
    $result = p6Evaluate($rows, $scope);
    expect($result['claims'])->toHaveCount(2)->and($result['coverage'][0]['status'])->toBe('text_spans_covered')
        ->and($result['coverage'][0]['review_required'])->toBeTrue();
});

test('P6 coverage does not certify atomicity of compound claims or invent records for empty results', function () {
    $scope = p6Scope('Primera proposición. Segunda proposición.');
    $compound = P6Fixtures::row($scope['writing_blocks'][0]['content']);
    $result = p6Evaluate([$compound], $scope);
    expect($result['coverage'][0]['status'])->toBe('text_spans_covered')
        ->and($result['semantic_checks_pending'])->toContain('atomicity_and_complete_scientific_coverage');
    $empty = p6Evaluate([], $scope);
    expect($empty['claims'])->toBe([])->and($empty['coverage'][0]['status'])->toBe('no_claims_proposed')
        ->and($empty['coverage'][0]['uncovered_segments'])->toBe([$scope['writing_blocks'][0]['content']]);
    $scope['writing_blocks'] = [['id' => 'heading', 'block_type' => 'heading', 'content' => 'Resultados']];
    expect(p6Evaluate([], $scope)['coverage'])->toBe([]);
});

test('P6 tolerates whitespace only when localizing source text', function () {
    $scope = p6Scope("No demuestra\u{00A0}causalidad.\nEfecto -18 puntos.");
    $row = P6Fixtures::row('No demuestra causalidad. Efecto -18 puntos.');
    expect(p6Evaluate([$row], $scope)['technical_valid'])->toBeTrue();
    $row['source_text'] = 'Demuestra causalidad. Efecto 18 puntos.';
    expect(p6Evaluate([$row], $scope)['error'])->toBe('unlocatable_source_text');
});

test('P6 rejects malformed schemas and unanchored or duplicate claims', function (string $case, string $error) {
    $scope = p6Scope();
    $row = P6Fixtures::row($scope['writing_blocks'][0]['content']);
    $rows = [$row];
    switch ($case) {
        case 'unknown_block': $rows[0]['block_ref'] = 'foreign';
            break;
        case 'invented_quote': $rows[0]['source_text'] = 'Texto inexistente.';
            break;
        case 'duplicate': $rows[] = $row;
            break;
        case 'heading': $scope['writing_blocks'][0]['block_type'] = 'heading';
            break;
        case 'extra_page': $rows[0]['page'] = 1;
            break;
        case 'bad_status': $rows[0]['evidence_status'] = 'hallucinated';
            break;
        case 'blank': $rows[0]['source_text'] = "\u{00A0}";
            break;
        case 'refs_object': $rows[0]['candidate_evidence_refs'] = (object) [];
            break;
        case 'duplicate_ref': $rows[0]['candidate_evidence_refs'] = ['x', 'x'];
            break;
        case 'missing_note': unset($rows[0]['assessment_note']);
            break;
    }
    $result = p6Evaluate($rows, $scope);
    expect($result['error'])->toBe($error)->and($result['claims'])->toBe([]);
})->with([
    ['unknown_block', 'unknown_or_nonparagraph_block'], ['invented_quote', 'unlocatable_source_text'],
    ['duplicate', 'duplicate_claim'], ['heading', 'unknown_or_nonparagraph_block'],
    ['extra_page', 'invalid_claim_schema'], ['bad_status', 'invalid_claim_schema'],
    ['blank', 'invalid_claim_schema'], ['refs_object', 'invalid_claim_schema'],
    ['duplicate_ref', 'invalid_claim_schema'], ['missing_note', 'invalid_claim_schema'],
]);

test('P6 rejects malformed response roots', function (string $json, string $error) {
    expect((new P6ResultValidator)->evaluate($json, p6Scope())['error'])->toBe($error);
})->with([['{broken', 'invalid_json'], ['{}', 'invalid_claim_list'], ['null', 'invalid_claim_list'], ['[null]', 'invalid_claim_schema'], ['[[]]', 'invalid_claim_schema']]);

test('P6 retains a partial support proposal when the candidate only covers the immediate effect', function () {
    $text = 'La mejora de 18 puntos se mantiene a doce semanas.';
    $row = P6Fixtures::row($text, refs: ['evidence:10:C06'], status: 'partial');
    $row['assessment_note'] = 'El pasaje respalda la magnitud inmediata, pero no el mantenimiento a doce semanas.';
    $result = p6Evaluate([$row], p6Scope($text));
    expect($result['technical_valid'])->toBeTrue()->and($result['claims'][0]['evidence_status'])->toBe('partial')
        ->and($result['claims'][0]['evidence_links'][0]['fragment'])->toBe('Resultado: mejora de 18 puntos.')
        ->and($result['claims'][0]['evidence_status_is_proposal'])->toBeTrue();
});

test('P6 preserves proposed contradictory support without deciding hallucination or changing the source', function () {
    $text = 'El estudio reporta una reducción de 18 puntos.';
    $row = P6Fixtures::row($text, refs: ['evidence:10:C06'], status: 'contradictory');
    $row['assessment_note'] = 'La fuente declara mejora y la proposición reducción; verificar dirección y comparabilidad.';
    $result = p6Evaluate([$row], p6Scope($text));
    expect($result['technical_valid'])->toBeTrue()->and($result['claims'][0]['evidence_status'])->toBe('contradictory')
        ->and($result['claims'][0]['evidence_links'][0]['fragment'])->toBe('Resultado: mejora de 18 puntos.')
        ->and(array_key_exists('is_hallucination', $result['claims'][0]))->toBeFalse();
    // Identical numeric tokens cannot resolve an opposition expressed in words.
    expect(array_column($result['claims'][0]['warnings'], 'code'))->not->toContain('numeric_token_not_in_candidates');
});
