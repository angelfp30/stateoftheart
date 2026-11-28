<?php

namespace App\Services\Products;

use App\Services\Extraction\P1Prompt;
use App\Support\BibliographicMetadata;

/** Autonomous offline presentation. All source text is escaped; no scientific verdicts. */
final class ScientificReportHtml
{
    /** @var array<string,string> */
    private array $sources = [];

    /** @var array<string,array<string,mixed>> */
    private array $evidence = [];

    /** @var array<string,string> */
    private array $blocks = [];

    private const LABELS = [
        'technically_complete' => 'Conformidad técnica completa',
        'partial' => 'Parcial', 'completed' => 'Completado técnicamente', 'failed' => 'Fallido',
        'uncertain' => 'Resultado incierto', 'pending' => 'Pendiente', 'queued' => 'En cola',
        'running' => 'En proceso', 'interrupted' => 'Interrumpido', 'cancelled' => 'Cancelado',
        'waiting' => 'En espera', 'prepared' => 'Preparado', 'sending' => 'Envío en curso',
        'response_recorded' => 'Respuesta registrada', 'supported' => 'Con respaldo documental técnico',
        'insufficient' => 'Información insuficiente', 'unverifiable' => 'No verificable técnicamente',
        'present' => 'Presente', 'not_declared' => 'No declarado', 'not_applicable' => 'No aplicable',
        'traceable' => 'Enlaces documentales trazables', 'needs_review' => 'Requiere revisión',
        'used' => 'Uso propuesto', 'not_used' => 'Sin uso propuesto', 'ambiguous' => 'Ambiguo',
        'sufficient' => 'Suficiente según la propuesta', 'absent' => 'Sin respaldo propuesto',
        'contradictory' => 'Contradictorio según la propuesta',
        'similarity' => 'Similitud', 'difference' => 'Diferencia', 'trend' => 'Tendencia',
        'contradiction' => 'Contradicción', 'research_gap' => 'Brecha de investigación',
        'declared' => 'Declarada', 'inferred' => 'Inferida', 'methodological' => 'Metodológica',
        'theoretical' => 'Teórica', 'contradictory_evidence' => 'Evidencia contradictoria',
        'population_sample' => 'Población o muestra', 'knowledge' => 'Conocimiento',
        'comparable' => 'Comparable según la propuesta', 'not_comparable' => 'No comparable',
        'uncertain_comparability' => 'Comparabilidad incierta',
        'complementary' => 'Complementaria según la propuesta', 'undetermined' => 'Comparabilidad no determinada',
        'uncovered_text' => 'Texto con segmentos sin cubrir', 'no_claims_proposed' => 'Sin afirmaciones propuestas',
        'text_spans_covered' => 'Intervalos textuales cubiertos', 'not_verified' => 'No verificada',
        'page_matches' => 'Página coincidente en el control técnico', 'attributable' => 'Procedencia atribuible técnicamente',
        'planned' => 'Incluido en el plan', 'considered_not_planned' => 'Considerado, fuera del plan',
        'unselected_usage_proposed' => 'Se propone uso de evidencia no seleccionada.',
        'unselected_writing_reference' => 'El texto contiene una referencia no seleccionada.',
        'selected_source_not_used' => 'Una fuente seleccionada no tiene uso propuesto.',
        'protected_source_not_used' => 'Una fuente protegida no tiene uso propuesto.',
        'unselected_finding_not_promoted' => 'Hallazgo no seleccionado: no se promueve retrospectivamente.',
        'fragment_or_provider_page_unverified' => 'Fragmento o página del proveedor sin acreditación técnica.',
        'unknown_citation_label' => 'Marcador de cita desconocido.',
        'citation_candidate_document_mismatch' => 'El documento candidato no coincide con la cita.',
        'no_identifiable_candidate_support' => 'Sin evidencia candidata identificable.',
        'numeric_token_not_in_candidates' => 'Una cifra no aparece en los fragmentos candidatos.',
        'scope_wording_requires_semantic_review' => 'El alcance de la redacción requiere revisión semántica.',
        'unknown_or_foreign_evidence' => 'Referencia de evidencia desconocida o ajena.',
        'unknown_finding' => 'Hallazgo desconocido.',
    ];

    /** @param array<string,mixed> $data */
    public function render(array $data): string
    {
        $this->sources = $this->evidence = $this->blocks = [];
        foreach ($data['extraction'] as $document) {
            $name = '['.$document['label'].'] '.$document['original_name'];
            $this->sources[$document['document_ref']] = $name;
            foreach ($document['extraction']['facts'] ?? [] as $fact) {
                $this->sources[$fact['id']] = '['.$document['label'].'] '.(P1Prompt::FIELDS[$fact['field_code']] ?? $fact['field_code']);
            }
            foreach ($document['extraction']['evidence'] ?? [] as $item) {
                $this->evidence[$item['id']] = $item;
            }
        }
        foreach ($data['findings']['findings'] ?? [] as $index => $finding) {
            $this->sources[$finding['id']] = 'Hallazgo '.($index + 1).': '.$finding['proposal']['description'];
        }
        foreach ($data['writing']['writing_blocks'] ?? [] as $index => $block) {
            $this->blocks[$block['id']] = 'Bloque '.($index + 1);
        }
        $html = '<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Reporte científico</title><style>'.self::css().'</style></head><body><main>';
        $html .= '<header><p class="eyebrow">Estado del arte · Reporte de análisis</p><h1>'.$this->e($data['topic']).'</h1><p class="status">'.$this->state($data['availability']).' · Revisión científica pendiente</p></header>';
        $html .= '<aside class="notice"><h2>Advertencias científicas</h2><p>'.$this->e($data['notice']).'</p><p>Las correspondencias y los estados de respaldo son propuestas semánticas. La cobertura textual no acredita exhaustividad científica.</p>';
        if ($data['availability'] === 'partial') {
            $html .= '<p><strong>PRODUCTO PARCIAL. No constituye un resultado definitivo. Las secciones ausentes no equivalen a resultados vacíos válidos.</strong></p>';
        }
        $html .= '</aside><nav aria-label="Secciones del reporte">';
        foreach (['characterization' => 'Caracterización', 'findings' => 'Hallazgos', 'gaps' => 'Brechas',
            'selection' => 'Selección', 'utilization' => 'Utilización', 'traceability' => 'Trazabilidad',
            'writing' => 'Síntesis', 'diagnostics' => 'Indicadores y diagnósticos', 'references' => 'Referencias'] as $id => $title) {
            $html .= '<a href="#'.$id.'">'.$title.'</a> ';
        }
        $html .= '</nav>'.$this->characterization($data);
        $html .= $this->findings('findings', 'Hallazgos comparativos', $data['findings']['findings'] ?? null);
        $html .= $this->findings('gaps', 'Brechas declaradas e inferidas', $data['gaps']);
        $html .= $this->selection($data).$this->utilization($data).$this->claims($data);
        $html .= '<section id="writing"><h2>Síntesis persistida P4</h2>';
        if (! $data['docx_available']) {
            $html .= $this->empty();
        } else {
            foreach ($data['writing']['writing_blocks'] as $block) {
                $html .= '<article class="writing"><h3>'.$this->e($this->blocks[$block['id']]).'</h3><p class="source-text">'.$this->e($block['content']).'</p>'.$this->technical($block).'</article>';
            }
        }
        $html .= $this->technical($data['writing'] ?? []);
        $html .= '</section>'.$this->diagnostics($data).'<section id="references"><h2>Referencias documentales</h2><p>'.$this->e(($data['format_version'] ?? 1) === 2 ? BibliographicMetadata::NOTICE : ScientificProductRenderer::REFERENCE_NOTE).'</p>';
        $rows = [];
        foreach ($data['references'] as $reference) {
            $metadata = array_diff_key($reference, ['extraction' => true]);
            $rows[] = [$this->e('['.$reference['label'].']'), $this->e(BibliographicMetadata::reference($reference, false)),
                (isset($reference['bibliographic_metadata']) ? $this->e(BibliographicMetadata::NOTICE) : 'Metadatos bibliográficos no verificados; alternativa documental.').$this->technical($metadata)];
        }
        $html .= $this->table(['Marcador conservado', 'Fuente utilizada', 'Disponibilidad bibliográfica'], $rows);
        $html .= '</section><footer><p>Reporte privado y autónomo. El JSON técnico se conserva por separado sin modificar su contrato.</p>';
        $html .= $this->technical(array_intersect_key($data, array_flip(['format_version', 'run_id', 'project_id', 'input_fingerprint', 'run_status', 'run_error', 'simulation_only'])));

        return $html.'</footer></main></body></html>';
    }

    /** @param array<string,mixed> $data */
    private function characterization(array $data): string
    {
        $html = '<section id="characterization"><h2>Caracterización por artículo</h2><p>Los controles de respaldo documental son técnicos. Un campo con contexto no acredita por sí solo un país declarado. Revista y cuartil no son campos C01–C09.</p>';
        foreach ($data['extraction'] as $document) {
            $html .= '<article><h3>'.$this->e($this->sources[$document['document_ref']]).'</h3>';
            if ($document['extraction'] === null) {
                $html .= $this->empty();
            } else {
                $rows = [];
                foreach (P1Prompt::FIELDS as $code => $name) {
                    $facts = array_values(array_filter($document['extraction']['facts'], fn ($fact) => $fact['field_code'] === $code));
                    if ($facts === []) {
                        $rows[] = [$this->e($code.' · '.$name), 'Sin dato disponible', 'Información insuficiente', 'Sin propuesta persistida'];
                    }
                    foreach ($facts as $fact) {
                        $value = '<p class="source-text">'.$this->e($fact['accepted_value']).'</p>';
                        if ($fact['assessment'] !== 'supported') {
                            $value .= '<details><summary>Propuesta no aceptada técnicamente</summary><p>'.$this->e($fact['proposal']['value']).'</p></details>';
                        }
                        $note = $this->e($fact['proposal']['uncertainty_note']);
                        $note .= '<p>'.$this->state($fact['assessment']).'</p>'.$this->evidenceRefs($fact['evidence_refs']);
                        $rows[] = [$this->e($code.' · '.$name), $value,
                            $this->state($fact['accepted_availability']), $note.$this->technical($fact)];
                    }
                }
                $html .= $this->table(['Campo científico', 'Contenido aceptado técnicamente', 'Disponibilidad', 'Reservas y evidencia'], $rows);
                $html .= '<details class="evidence"><summary>Fragmentos documentales de este artículo</summary>';
                foreach ($document['extraction']['evidence'] as $item) {
                    $html .= $this->fragment($item);
                }
                $html .= '</details>';
            }
            $html .= '<p class="muted">Revista y cuartil: sin metadatos verificados disponibles. No se infieren de la extracción ni se asigna elegibilidad Q1/Q2.</p>';
            $html .= $this->technical(array_diff_key($document, ['extraction' => true])).'</article>';
        }

        return $html.'</section>';
    }

    /** @param list<array<string,mixed>>|null $findings */
    private function findings(string $id, string $title, ?array $findings): string
    {
        $html = '<section id="'.$id.'"><h2>'.$title.'</h2><p>Propuestas de relaciones científicas; no constituyen verificaciones definitivas.</p>';
        if ($findings === null) {
            return $html.$this->empty().'</section>';
        }
        if ($findings === []) {
            return $html.'<p>El resultado disponible no contiene propuestas en esta sección.</p></section>';
        }
        foreach ($findings as $finding) {
            $proposal = $finding['proposal'];
            $html .= '<article><h3>'.$this->state($proposal['type']).': '.$this->e($proposal['description']).'</h3>';
            if ($proposal['type'] === 'research_gap') {
                $html .= '<p><strong>Origen: '.$this->state($proposal['gap_origin']).' · Categoría: '.$this->state($proposal['gap_category']).'</strong></p>';
            }
            $html .= '<p>'.$this->e($proposal['justification']).'</p><p>'.$this->e($proposal['uncertainty_note']).'</p>';
            $html .= '<p>Evaluación de enlaces: '.$this->state($finding['assessment']).'. Relación científica pendiente de revisión.</p>';
            $html .= '<p>Comparabilidad: '.$this->state($proposal['comparison']['status']).'</p><p>'.$this->refs($proposal['related_document_refs']).'</p>';
            $html .= '<details><summary>Base documental de la comparación</summary>';
            foreach ($proposal['comparison']['basis'] as $basis) {
                $html .= '<p>'.$this->source($basis['fact_ref']).'</p><blockquote>'.$this->e($basis['quote']).'</blockquote>';
            }
            $html .= $this->evidenceRefs($proposal['evidence_refs']).'</details>'.$this->technical($finding).'</article>';
        }

        return $html.'</section>';
    }

    /** @param array<string,mixed> $data */
    private function selection(array $data): string
    {
        $html = '<section id="selection"><h2>Selección previa a la redacción</h2>';
        $selection = $data['selection'];
        if ($selection === null) {
            return $html.$this->empty().'</section>';
        }
        foreach ($selection['planned_axes'] ?? [] as $axis) {
            $html .= '<h3>'.$this->e($axis['title']).'</h3><p>'.$this->e($axis['purpose']).'</p><p>'.$this->e($axis['uncertainty_note']).'</p>'.$this->technical($axis);
        }
        $rows = [];
        foreach (['fact_decisions' => 'fact_ref', 'finding_decisions' => 'finding_ref'] as $kind => $key) {
            foreach ($selection['selection_snapshot'][$kind] ?? [] as $decision) {
                $rows[] = [$this->source($decision[$key]), $decision['selected'] ? 'Seleccionado' : 'No seleccionado',
                    $this->e($decision['reason']).$this->technical($decision)];
            }
        }
        $html .= $this->table(['Dato o hallazgo', 'Decisión P3', 'Justificación conservada'], $rows);
        $coverage = [];
        foreach ($selection['document_coverage'] ?? [] as $ref => $state) {
            $coverage[] = [$this->source($ref), $this->state($state)];
        }

        $html .= '<p>Contextos protegidos, sin promoción retrospectiva: '.$this->refs($selection['protected_finding_refs'] ?? []).'</p>';

        return $html.$this->table(['Documento', 'Planificación documental'], $coverage).$this->technical($selection).'</section>';
    }

    /** @param array<string,mixed> $data */
    private function utilization(array $data): string
    {
        $html = '<section id="utilization"><h2>Utilización de evidencia propuesta</h2><p>La selección P3 y el uso propuesto P5 son decisiones distintas; no se reescribe la selección.</p>';
        $usage = $data['utilization'];
        if ($usage === null) {
            return $html.$this->empty().'</section>';
        }
        $html .= $this->annotationStatus($usage);
        $rows = [];
        foreach ($usage['usage_matches'] ?? [] as $match) {
            $status = $this->state($match['usage_status']);
            if (! $match['selected'] && $match['usage_status'] !== 'not_used') {
                $status .= '<p class="warning">Uso propuesto de fuente no seleccionada.</p>';
            }
            $rows[] = [$this->source($match['source_ref']), $match['selected'] ? 'Seleccionado' : 'No seleccionado',
                $status, $this->block($match['block_ref']).'<blockquote>'.$this->e($match['matched_text']).'</blockquote>',
                $this->e($match['explanation']).($match['protected'] ? '<p>Fuente protegida.</p>' : '').$this->technical($match)];
        }
        $html .= $this->table(['Fuente', 'Selección previa', 'Uso propuesto', 'Ubicación y texto', 'Justificación y reservas'], $rows);
        $summary = [];
        foreach ($usage['source_usage'] ?? [] as $source) {
            $summary[] = [$this->source($source['source_ref']), $this->state($source['usage_status']),
                $source['selected'] ? 'Seleccionado' : 'No seleccionado'];
        }
        $html .= '<h3>Estado de uso por fuente</h3>'.$this->table(['Fuente', 'Uso global propuesto', 'Selección previa'], $summary);
        $html .= $this->warnings($usage['warnings'] ?? []);

        return $html.$this->technical($usage).'</section>';
    }

    /** @param array<string,mixed> $data */
    private function claims(array $data): string
    {
        $html = '<section id="traceability"><h2>Trazabilidad de afirmaciones</h2><p>Afirmación → fragmento del texto → documento y evidencia candidata → página, cuando fue acreditada técnicamente. El estado de respaldo sigue siendo una propuesta semántica.</p>';
        $trace = $data['traceability'];
        if ($trace === null) {
            return $html.$this->empty().'</section>';
        }
        $html .= $this->annotationStatus($trace);
        foreach ($trace['claims'] ?? [] as $index => $claim) {
            $html .= '<article><h3>Afirmación '.($index + 1).'</h3><p class="source-text">'.$this->e($claim['claim_text']).'</p>';
            $html .= '<p>Origen en '.$this->block($claim['block_ref']).':</p><blockquote>'.$this->e($claim['source_text']).'</blockquote>';
            $html .= '<p><strong>Respaldo propuesto: '.$this->state($claim['evidence_status']).'</strong></p><p>'.$this->e($claim['assessment_note']).'</p>';
            if ($claim['evidence_links'] === []) {
                $html .= '<p class="warning">Sin evidencia candidata enlazada; no se fabrica soporte documental.</p>';
            }
            foreach ($claim['evidence_links'] as $link) {
                $html .= $this->fragment($link);
            }
            $html .= $this->warnings($claim['warnings']).$this->warnings($claim['reference_errors']).$this->technical($claim).'</article>';
        }
        $html .= '<h3>Cobertura textual y revisión pendiente</h3><p>La cobertura semántica permanece no verificada, incluso cuando todos los intervalos textuales están cubiertos. No se calcula un porcentaje.</p>';
        foreach ($trace['coverage'] ?? [] as $coverage) {
            $html .= '<article><h4>'.$this->block($coverage['block_ref']).' · '.$this->state($coverage['status']).'</h4><p>Revisión científica obligatoria. Cobertura semántica: no verificada.</p>';
            if ($coverage['uncovered_segments'] !== []) {
                $html .= '<details><summary>Segmentos sin cubrir</summary>';
                foreach ($coverage['uncovered_segments'] as $segment) {
                    $html .= '<blockquote>'.$this->e($segment).'</blockquote>';
                }
                $html .= '</details>';
            }
            $html .= $this->technical($coverage).'</article>';
        }

        return $html.$this->technical($trace).'</section>';
    }

    /** @param array<string,mixed> $data */
    private function diagnostics(array $data): string
    {
        $html = '<section id="diagnostics"><h2>Indicadores existentes y diagnósticos</h2><p>Conteos técnicos persistidos; no miden exactitud ni calidad científica.</p>';
        $rows = [];
        foreach ($data['extraction'] as $document) {
            $rows[] = [$this->source($document['document_ref']), 'Propuestas con respaldo documental técnico (P1)',
                $this->e($document['extraction']['supported_count'] ?? null)];
        }
        $rows[] = ['Comparación del conjunto', 'Hallazgos candidatos para selección (P2)', $this->e($data['findings']['candidate_count'] ?? null)];
        $html .= $this->table(['Alcance', 'Indicador definido', 'Valor persistido'], $rows);
        $rows = [];
        foreach ($data['units'] as $unit) {
            $rows[] = [$this->e($unit['stage']), $this->state($unit['state']),
                $unit['error'] === null ? 'Sin diagnóstico de error registrado' : 'Se registró un fallo o incertidumbre; consulte el detalle técnico.',
                $this->technical($unit)];
        }
        $html .= $this->table(['Etapa', 'Estado técnico', 'Diagnóstico', 'Detalle'], $rows);
        $html .= '<h3>Cobertura de requisitos académicos</h3>';
        $html .= $this->table(['Requisito', 'Fuente contractual', 'Disponibilidad y límites'], [
            ['País del estudio', 'C01: país y contexto', 'Se conserva el contenido declarado. Contexto presente no equivale a país conocido; no se infiere de autores o afiliaciones.'],
            ['Revista', 'Metadatos bibliográficos separados de C01–C09', 'Sin metadatos verificados disponibles.'],
            ['Cuartil de revista', 'CiteScore Percentile de Scopus; evaluación externa', 'Sin dato verificado. Requiere percentil, año, categoría, fuente y fecha de consulta. No se asignan cuartiles ni se bloquea el MVP.'],
        ]);

        return $html.'</section>';
    }

    /** @param array<string,mixed> $annotation */
    private function annotationStatus(array $annotation): string
    {
        return ($annotation['technical_valid'] ?? false)
            ? '<p>Propuesta técnicamente válida; revisión semántica y científica pendiente.</p>'
            : '<p class="warning">Resultado técnicamente incompleto o inválido. Las propuestas disponibles se conservan para revisión; no acreditan un resultado definitivo.</p>';
    }

    /** @param array<string,mixed> $item */
    private function fragment(array $item): string
    {
        $document = $item['document_ref'] ?? 'document:'.$item['document_id'];
        $html = '<div class="fragment"><p><strong>'.$this->source($document).'</strong> · Página: '.$this->e($item['page_nullable'] ?? null).'</p>';
        $html .= '<p class="muted">Localización documental; no certifica el respaldo científico. Contraste: '.$this->state($item['comparison']['status'] ?? null).'</p>';
        $html .= '<blockquote>'.$this->e($item['fragment']).'</blockquote>';
        $technical = array_diff_key($item, array_flip(['fragment', 'local', 'provider_annotation']));

        return $html.$this->technical($technical).'</div>';
    }

    /** @param list<string> $refs */
    private function evidenceRefs(array $refs): string
    {
        if ($refs === []) {
            return '<p>Sin referencias de evidencia.</p>';
        }
        $html = '<details><summary>Evidencia vinculada</summary>';
        foreach ($refs as $ref) {
            $html .= isset($this->evidence[$ref]) ? $this->fragment($this->evidence[$ref]) : '<p>Referencia no resuelta; consulte el registro técnico.</p>';
        }

        return $html.'</details>';
    }

    /** @param list<array<string,mixed>> $warnings */
    private function warnings(array $warnings): string
    {
        $html = '';
        foreach ($warnings as $warning) {
            $html .= '<aside class="warning"><p>'.$this->e(self::LABELS[$warning['code']] ?? 'Advertencia adicional pendiente de revisión.').'</p>'.$this->technical($warning).'</aside>';
        }

        return $html;
    }

    /** @param list<string> $refs */
    private function refs(array $refs): string
    {
        return implode('; ', array_map(fn ($ref) => $this->source($ref), $refs));
    }

    private function source(string $ref): string
    {
        return $this->e($this->sources[$ref] ?? 'Fuente no resuelta; consulte el registro técnico');
    }

    private function block(?string $ref): string
    {
        return $this->e($ref === null ? 'Sin bloque asociado' : ($this->blocks[$ref] ?? 'Bloque no resuelto'));
    }

    private function state(?string $state): string
    {
        return $this->e($state === null ? 'No disponible' : (self::LABELS[$state] ?? 'Estado pendiente de revisión; consulte el registro técnico'));
    }

    private function e(mixed $value): string
    {
        return htmlspecialchars($value === null ? 'No disponible' : (string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** @param array<string,mixed> $record */
    private function technical(array $record): string
    {
        return '<details class="technical"><summary>Datos técnicos y registro original</summary><pre>'.$this->e(json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)).'</pre></details>';
    }

    private function empty(): string
    {
        return '<p class="muted">Resultado no disponible en esta ejecución. No se presenta como resultado definitivo.</p>';
    }

    /** @param list<string> $headers
     * @param  list<list<string>>  $rows  Cells contain only escaped source text or internal markup.
     */
    private function table(array $headers, array $rows): string
    {
        if ($rows === []) {
            return '<p>Sin registros disponibles en esta sección.</p>';
        }
        $html = '<div class="table-wrap"><table><thead><tr>';
        foreach ($headers as $header) {
            $html .= '<th scope="col">'.$this->e($header).'</th>';
        }
        $html .= '</tr></thead><tbody>';
        foreach ($rows as $row) {
            $html .= '<tr>';
            foreach ($row as $cell) {
                $html .= '<td>'.$cell.'</td>';
            }
            $html .= '</tr>';
        }

        return $html.'</tbody></table></div>';
    }

    private static function css(): string
    {
        return <<<'CSS'
:root{color-scheme:light;font-family:Georgia,"Times New Roman",serif;color:#26333b;background:#edf0f2}*{box-sizing:border-box}body{margin:0}main{max-width:1280px;margin:0 auto;background:#fff;padding:48px}header{border-bottom:3px solid #364f60;padding-bottom:24px}h1{font-size:2rem;line-height:1.3}h2{font-size:1.55rem;color:#203e50}h3{font-size:1.15rem}p,li,td{line-height:1.6;overflow-wrap:anywhere}.eyebrow,.status,nav,summary,th{font-family:system-ui,sans-serif}.eyebrow,.muted{color:#57646d}.status{font-weight:600}nav{display:flex;flex-wrap:wrap;gap:12px;padding:20px 0}a{color:#234f69}section{padding:24px 0;border-bottom:1px solid #ccd5da}article{padding:18px 0;border-top:1px solid #e1e6e9}.notice{background:#f2f5f7;border-left:5px solid #526d80;padding:16px 24px;margin:24px 0}.warning{background:#fff5df;border-left:4px solid #9e6e21;padding:8px 16px;margin:12px 0}.table-wrap{overflow-x:auto}table{width:100%;border-collapse:collapse;margin:16px 0;font-size:.95rem}th,td{padding:12px;border:1px solid #d5dde2;vertical-align:top;text-align:left}th{background:#edf2f5}details{margin:12px 0}summary{cursor:pointer;font-weight:600;color:#315267;padding:6px 0}.technical{font-size:.85rem;color:#596773}.technical pre{white-space:pre-wrap;overflow-wrap:anywhere;background:#f5f7f8;padding:12px}blockquote{margin:12px 0;padding:8px 16px;border-left:3px solid #c5d2db;white-space:pre-wrap}.source-text{white-space:pre-wrap}.fragment{padding:10px 0}footer{padding-top:24px;color:#596773}@media(max-width:700px){main{padding:20px}h1{font-size:1.5rem}th,td{padding:8px}}@media print{body{background:white}main{max-width:none;padding:0}nav{display:none}.table-wrap{overflow:visible}a{color:inherit}details.technical{display:none}article{break-inside:avoid}}
CSS;
    }
}
