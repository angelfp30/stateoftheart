<?php

use App\Services\Extraction\P1Prompt;
use App\Services\Extraction\P1ResultValidator;
use Tests\TestCase;

pest()->extend(TestCase::class);

function p1Row(array $changes = []): array
{
    return array_replace(['document_ref' => 'document:20', 'field_code' => 'C06',
        'value' => 'Resultado principal: mejora de 8 puntos.', 'availability' => 'present',
        'evidence_refs' => [str_repeat('a', 64)], 'uncertainty_note' => null], $changes);
}

function p1Evaluate(array $rows, ?string $source = null, string $status = 'attributable'): array
{
    return (new P1ResultValidator)->evaluate(json_encode($rows, JSON_THROW_ON_ERROR), 'document:20',
        [['id' => str_repeat('a', 64), 'status' => $status, 'fragment' => $source ?? 'Resultado principal: mejora de 8 puntos.']]);
}

test('P1 accepts literal evidence but leaves missing fields insufficient', function () {
    $result = p1Evaluate([p1Row()]);
    expect($result['schema_valid'])->toBeTrue()->and($result['supported_count'])->toBe(1)
        ->and($result['facts'][0]['accepted_value'])->toBe(p1Row()['value'])
        ->and($result['facts'][0]['scientific_verification'])->toBe('not_performed')
        ->and($result['fields']['C05'])->toBe(['assessment' => 'insufficient', 'reason' => 'missing_field']);
    expect(array_key_exists('availability', $result['fields']['C05']))->toBeFalse();
});

test('P1 rejects invented values, discordant quantities and bad citations', function (array $changes, string $reason) {
    $result = p1Evaluate([p1Row($changes)]);
    expect($result['facts'][0]['assessment'])->toBe('unverifiable')
        ->and($result['facts'][0]['reason'])->toBe($reason)
        ->and($result['facts'][0]['accepted_value'])->toBeNull()
        ->and($result['facts'][0]['accepted_availability'])->toBeNull()
        ->and($result['facts'][0]['proposal'])->toBe(p1Row($changes));
})->with([
    'wrong number' => [['value' => 'Resultado principal: mejora de 80 puntos.'], 'value_not_in_cited_fragment'],
    'invented country' => [['field_code' => 'C01', 'value' => 'País del estudio: Perú.'], 'value_not_in_cited_fragment'],
    'invented significance' => [['value' => 'Se demostró significación estadística p=0.01.'], 'value_not_in_cited_fragment'],
    'invented retention' => [['value' => 'La retención a doce semanas mejoró.'], 'value_not_in_cited_fragment'],
    'foreign document' => [['document_ref' => 'document:21'], 'foreign_document'],
    'unknown evidence' => [['evidence_refs' => [str_repeat('b', 64)]], 'invalid_evidence_reference'],
    'mixed citations' => [['evidence_refs' => [str_repeat('a', 64), str_repeat('b', 64)]], 'invalid_evidence_reference'],
]);

test('P1 does not accept partial numbers or discard signs and decimals', function (string $value, string $source) {
    $result = p1Evaluate([p1Row(['value' => $value])], $source);
    expect($result['facts'][0]['assessment'])->toBe('unverifiable');
})->with([['8 puntos', '18 puntos'], ['8 puntos', '1.8 puntos'], ['3 puntos', '-3 puntos'], ['3 puntos', '+3 puntos'], ['3', '3.14']]);

test('P1 has conservative country, future work and declared gap scope checks', function (string $code, string $value, string $assessment) {
    $result = p1Evaluate([p1Row(['field_code' => $code, 'value' => $value])], $value);
    expect($result['facts'][0]['assessment'])->toBe($assessment);
})->with([
    ['C01', 'Afiliación de autores: Perú.', 'unverifiable'],
    ['C01', 'Contexto: campus urbano. País no declarado.', 'supported'],
    ['C08', 'Trabajo futuro: no se propone una agenda explícita adicional.', 'unverifiable'],
    ['C08', 'Trabajo futuro declarado: evaluar retención.', 'supported'],
    ['C09', 'No se evaluó retención a doce semanas.', 'unverifiable'],
    ['C09', 'Brecha declarada S05: falta estudiar retención.', 'supported'],
]);

test('absence needs explicit field-scoped evidence and is separate from not applicable', function () {
    $row = p1Row(['field_code' => 'C09', 'value' => null, 'availability' => 'not_declared']);
    $absent = p1Evaluate([$row], 'No se formula una brecha de investigación explícita en este documento.');
    expect($absent['facts'][0])->toMatchArray(['assessment' => 'supported', 'accepted_availability' => 'not_declared', 'accepted_value' => null]);
    foreach ([array_replace($row, ['evidence_refs' => []]), $row] as $proposal) {
        $result = p1Evaluate([$proposal], 'No se evaluó retención a doce semanas.');
        expect($result['facts'][0]['assessment'])->toBe('insufficient')
            ->and($result['facts'][0]['accepted_availability'])->toBeNull();
    }
    $notApplicable = p1Evaluate([array_replace($row, ['availability' => 'not_applicable'])], 'Brecha: no aplica.');
    expect($notApplicable['facts'][0]['accepted_availability'])->toBe('not_applicable');
    $notApplicable = p1Evaluate([array_replace($row, ['availability' => 'not_applicable'])], 'No se formula una brecha de investigación explícita.');
    expect($notApplicable['facts'][0]['assessment'])->toBe('insufficient');
});

test('an absence declaration about another field does not establish the requested absence', function () {
    $result = p1Evaluate([p1Row(['field_code' => 'C08', 'value' => null, 'availability' => 'not_declared'])],
        'No se formula una brecha explícita. Trabajo futuro declarado: evaluar retención.');
    expect($result['facts'][0]['assessment'])->toBe('insufficient');
});

test('unattributable or insufficient retrieval is never accepted as P1 evidence', function (string $status) {
    $result = p1Evaluate([p1Row()], null, $status);
    expect($result['supported_count'])->toBe(0)->and($result['facts'][0]['reason'])->toBe('invalid_evidence_reference');
})->with(['unverifiable', 'insufficient']);

test('P1 retains multiple results without accepting duplicate rows', function () {
    $other = p1Row(['value' => 'Control: sin cambio.']);
    $result = p1Evaluate([p1Row(), $other], p1Row()['value'].' Control: sin cambio.');
    expect($result['supported_count'])->toBe(2)->and($result['fields']['C06']['assessment'])->toBe('supported');
    expect(p1Evaluate([p1Row(), p1Row()])['schema_valid'])->toBeFalse();
});

test('invalid P1 structures cannot publish partly validated facts', function (string $json) {
    $result = (new P1ResultValidator)->evaluate($json, 'document:20', []);
    expect($result['schema_valid'])->toBeFalse()->and($result['facts'])->toBe([])
        ->and($result['supported_count'])->toBe(0)->and($result['fields']['C01']['assessment'])->toBe('unverifiable');
})->with([
    'not JSON', '{}', '{"facts":[]}', 'null', '[1]',
    json_encode([p1Row(), ['document_ref' => 'document:20']]),
    json_encode([p1Row(['field_code' => 'Q1'])]),
    json_encode([p1Row(['value' => 8])]),
    json_encode([p1Row(['availability' => 'insufficient'])]),
    json_encode([p1Row(['evidence_refs' => 'citation'])]),
    json_encode([p1Row(['evidence_refs' => ['a', 'a']])]),
    json_encode([p1Row(['page' => 1])]),
    json_encode([p1Row(['availability' => 'not_declared', 'value' => 'Invented'])]),
    json_encode([p1Row(['value' => null])]),
]);

test('an empty valid list is insufficient, not confirmed absence', function () {
    $result = p1Evaluate([]);
    expect($result['schema_valid'])->toBeTrue()->and($result['supported_count'])->toBe(0)
        ->and(array_unique(array_column($result['fields'], 'assessment')))->toBe(['insufficient']);
});

test('P1 prompt is versioned and excludes bibliography and later stages from schema', function () {
    $snapshot = P1Prompt::snapshot();
    expect($snapshot['stage'])->toBe('P1')->and($snapshot['version'])->toBe('p1-extractive-v1')
        ->and(array_keys($snapshot['fields']))->toBe(['C01', 'C02', 'C03', 'C04', 'C05', 'C06', 'C07', 'C08', 'C09'])
        ->and($snapshot['schema']['items']['additionalProperties'])->toBeFalse()
        ->and($snapshot['schema']['items']['properties']['availability']['enum'])->toBe(['present', 'not_declared', 'not_applicable']);
});
