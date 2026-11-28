<?php

use App\Services\Products\ScientificProductData;
use App\Services\Products\ScientificProductRenderer;

/** Small presentation fixture, never an authority for persisted products. */
function presentationData(): array
{
    $hash = str_repeat('a', 64);
    $fact = ['id' => 'fact-secret', 'field_code' => 'C01', 'assessment' => 'supported',
        'accepted_value' => 'Contexto ficticio; país no declarado.', 'accepted_availability' => 'present',
        'proposal' => ['value' => 'Contexto ficticio; país no declarado.', 'uncertainty_note' => 'Sin inferir afiliación.'],
        'evidence_refs' => ['evidence-secret']];
    $evidence = ['id' => 'evidence-secret', 'document_ref' => 'document-secret', 'document_id' => 1,
        'fragment' => '<img src=x onerror=alert(1)> & fragmento α', 'page_nullable' => null,
        'comparison' => ['status' => 'page_matches'], 'sha256' => $hash];
    $extraction = ['facts' => [$fact], 'fields' => ['C01' => ['assessment' => 'supported']],
        'evidence' => [$evidence], 'supported_count' => 1];
    $document = ['label' => 'D1', 'original_name' => 'Sintético <script>alert(1)</script>.pdf',
        'document_ref' => 'document-secret', 'sha256' => $hash, 'extraction' => $extraction];
    $finding = ['id' => 'finding-secret', 'assessment' => 'traceable', 'candidate_for_p3' => true,
        'proposal' => ['type' => 'research_gap', 'description' => 'Brecha acotada al corpus', 'justification' => 'Reserva & comparación.',
            'uncertainty_note' => 'Propuesta, no verificación.', 'gap_origin' => 'inferred', 'gap_category' => 'methodological',
            'related_document_refs' => ['document-secret'], 'evidence_refs' => ['evidence-secret'],
            'comparison' => ['status' => 'undetermined', 'basis' => [['fact_ref' => 'fact-secret', 'quote' => 'Contexto ficticio.']]]]];
    $match = ['source_ref' => 'fact-secret', 'selected' => false, 'protected' => true,
        'usage_status' => 'ambiguous', 'block_ref' => 'block-secret', 'matched_text' => 'Texto real [D1]',
        'explanation' => 'Correspondencia semántica pendiente.'];
    $claim = ['claim_text' => 'Proposición & <b>sin HTML</b>', 'block_ref' => 'block-secret', 'source_text' => 'Texto real [D1]',
        'evidence_status' => 'partial', 'assessment_note' => 'Revisar respaldo.', 'evidence_links' => [$evidence],
        'warnings' => [['code' => 'fragment_or_provider_page_unverified']], 'reference_errors' => []];

    return ['format_version' => 1, 'run_id' => 1, 'project_id' => 1, 'input_fingerprint' => $hash,
        'run_status' => 'completed', 'run_error' => null, 'simulation_only' => true, 'scientifically_approved' => false,
        'availability' => 'technically_complete', 'docx_available' => true,
        'topic' => 'Tema </style><script>alert(1)</script> & α', 'notice' => ScientificProductData::NOTICE,
        'reference_policy' => ScientificProductData::REFERENCES, 'extraction' => [$document],
        'findings' => ['findings' => [$finding], 'candidate_count' => 1], 'gaps' => [$finding],
        'selection' => ['selection_snapshot' => ['fact_decisions' => [['fact_ref' => 'fact-secret', 'selected' => false, 'reason' => 'Dato auxiliar.']]],
            'planned_axes' => [['title' => 'Eje comparativo', 'purpose' => 'Relacionar evidencia.', 'uncertainty_note' => 'Pendiente de revisión.']],
            'document_coverage' => ['document-secret' => 'planned'], 'protected_finding_refs' => ['finding-secret']],
        'utilization' => ['technical_valid' => true, 'usage_matches' => [$match], 'source_usage' => [$match],
            'warnings' => [['code' => 'unselected_usage_proposed']]],
        'traceability' => ['technical_valid' => true, 'claims' => [$claim],
            'coverage' => [['block_ref' => 'block-secret', 'status' => 'uncovered_text', 'uncovered_segments' => ['Texto <pendiente>']]]],
        'writing' => ['writing_blocks' => [['id' => 'block-secret', 'block_type' => 'paragraph', 'content' => 'Texto real [D1]']]],
        'units' => [['stage' => 'P6', 'state' => 'completed', 'error' => null, 'result_sha256' => $hash]],
        'references' => [$document]];
}

function presentationHtml(string $html): DOMXPath
{
    $dom = new DOMDocument;
    $previous = libxml_use_internal_errors(true);
    try {
        expect($dom->loadHTML($html, LIBXML_NONET))->toBeTrue();
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }

    return new DOMXPath($dom);
}

test('scientific HTML is autonomous escaped legible and preserves reservations without exposing technical data initially', function () {
    $data = presentationData();
    $original = json_encode($data, JSON_THROW_ON_ERROR);
    $html = (new ScientificProductRenderer)->html($data);
    $xpath = presentationHtml($html);
    expect(json_encode($data, JSON_THROW_ON_ERROR))->toBe($original)
        ->and($xpath->query('//script|//img|//iframe|//object|//link|//@onerror|//@onclick')->length)->toBe(0)
        ->and($xpath->query('//style')->length)->toBe(1)
        ->and($xpath->query('//table')->length)->toBeGreaterThan(5)
        ->and($xpath->query('//details[@open]')->length)->toBe(0)
        ->and($xpath->query('//pre[not(ancestor::details)]')->length)->toBe(0)
        ->and($xpath->query('//h1')->item(0)->textContent)->toBe($data['topic'])
        ->and($html)->not->toContain('https://', 'http://', '@import');
    foreach ($xpath->query('//a') as $anchor) {
        expect($anchor->getAttribute('href'))->toStartWith('#');
    }
    $referenceText = $xpath->query('//section[@id="references"]')->item(0)->textContent;
    expect($referenceText)->not->toContain('"extraction"', 'Contexto ficticio', '"facts"')
        ->and($referenceText)->toContain('APA 7', 'Sintético <script>alert(1)</script>.pdf')
        ->and($xpath->query('//section[@id="writing"]//p[@class="source-text"]')->item(0)->textContent)->toBe('Texto real [D1]');
    foreach (iterator_to_array($xpath->query('//details[@class="technical"]')) as $node) {
        $node->parentNode?->removeChild($node);
    }
    $visible = $xpath->document->textContent;
    expect($visible)->not->toContain(str_repeat('a', 64), 'fact-secret', 'block-secret', 'document-secret', 'finding-secret')
        ->and($visible)->toContain('Ambiguo', 'Uso propuesto de fuente no seleccionada', 'no verificada',
            'Texto con segmentos sin cubrir', 'Página: No disponible', 'C01', 'País y contexto',
            'Revista', 'CiteScore', 'Sin inferir afiliación.', 'Inferida', 'Comparabilidad no determinada');
});

test('scientific HTML distinguishes missing sections invalid proposals and valid empty results', function () {
    $data = presentationData();
    $data['availability'] = 'partial';
    $data['docx_available'] = false;
    $data['selection'] = null;
    $data['findings'] = null;
    $data['gaps'] = [];
    $data['traceability'] = null;
    $data['utilization']['technical_valid'] = false;
    $data['extraction'][0]['extraction'] = null;
    $html = (new ScientificProductRenderer)->html($data);
    expect(presentationHtml($html)->document->textContent)->toContain('PRODUCTO PARCIAL', 'Resultado no disponible',
        'no contiene propuestas', 'técnicamente incompleto o inválido', 'No se presenta como resultado definitivo');
});
