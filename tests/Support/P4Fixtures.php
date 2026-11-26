<?php

namespace Tests\Support;

use App\Models\AnalysisRun;
use App\Services\Comparison\P2ResultValidator;
use App\Services\Selection\P3Prompt;
use App\Services\Selection\P3ResultValidator;
use App\Services\Writing\P4Prompt;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;

/** Request-only deterministic writer. Never reads expected results or the corpus reference. */
final class P4Fixtures
{
    public static function block(array $scope, int $position, string $content, array $codes, array $findingRefs = [], array $contextRefs = []): array
    {
        $facts = array_values(array_filter($scope['facts'], fn ($fact) => in_array($fact['field_code'], $codes, true)));
        $refs = [];
        $docs = [];
        foreach ($facts as $fact) {
            $refs = [...$refs, ...$fact['evidence_refs']];
            $docs[] = $fact['document_ref'];
        }
        $gaps = [];
        foreach ($scope['findings'] as $finding) {
            if (! in_array($finding['id'], $findingRefs, true)) {
                continue;
            }
            $refs = [...$refs, ...$finding['evidence_refs']];
            $docs = [...$docs, ...$finding['related_document_refs']];
            if ($finding['type'] === 'research_gap') {
                $gaps[] = ['finding_ref' => $finding['id'], 'origin' => $finding['gap_origin']];
            }
        }
        foreach ($scope['protected_context'] as $context) {
            if (in_array($context['id'], $contextRefs, true)) {
                foreach ($context['facts'] as $fact) {
                    $refs = [...$refs, ...$fact['evidence_refs']];
                    $docs[] = $fact['document_ref'];
                }
            }
        }
        $docs = array_values(array_unique($docs));
        $labels = array_column($scope['documents'], 'label', 'document_ref');
        foreach ($docs as $doc) {
            $marker = '['.$labels[$doc].']';
            if (! str_contains($content, $marker)) {
                $content .= ' '.$marker;
            }
        }

        return ['block_type' => 'paragraph', 'position' => $position, 'content' => $content,
            'related_document_refs' => $docs, 'related_finding_refs' => $findingRefs,
            'citation_refs' => array_values(array_unique($refs)), 'axis_refs' => array_column($scope['axes'], 'id'),
            'source_fact_refs' => array_column($facts, 'id'), 'context_refs' => $contextRefs, 'gap_origins' => $gaps];
    }

    public static function model(array $scope): array
    {
        $labels = array_column($scope['documents'], 'label', 'document_ref');
        $methods = array_values(array_filter($scope['facts'], fn ($fact) => $fact['field_code'] === 'C03'));
        $base = $methods[0]['value'] ?? '';
        $common = array_column(array_values(array_filter($methods, fn ($fact) => $fact['value'] === $base)), 'document_ref');
        $positive = [];
        $negative = [];
        $different = [];
        foreach ($scope['facts'] as $fact) {
            if ($fact['field_code'] !== 'C06') {
                continue;
            }
            $marker = '['.$labels[$fact['document_ref']].']';
            if (! in_array($fact['document_ref'], $common, true)) {
                $different[] = $marker;
            } elseif (preg_match('/mejora de ([0-9]+(?:[.,][0-9]+)?) puntos/u', $fact['value'], $match)) {
                $positive[] = $match[1].' puntos '.$marker;
            } elseif (preg_match('/reducción de ([0-9]+(?:[.,][0-9]+)?) puntos/u', $fact['value'], $match)) {
                $negative[] = $match[1].' puntos '.$marker;
            }
        }
        $text = $positive === [] ? 'La comparación requiere situar los resultados en sus condiciones documentadas.'
            : 'Bajo el método compartido, las mejoras de '.implode(' y ', $positive).' muestran convergencia de dirección sin demostrar equivalencia de magnitudes.';
        if ($negative !== []) {
            $text .= ' Esa convergencia contrasta con una reducción de '.implode(' y ', $negative).'; la divergencia requiere revisión y no demuestra por sí sola un mecanismo causal.';
        } else {
            $text .= ' Una diferencia de magnitud no establece por sí sola contradicción científica.';
        }
        if ($different !== []) {
            $text .= ' Los cambios de modalidad o condiciones de acceso '.implode(' ', $different).' se interpretan por separado, sin tratarlos como réplicas idénticas ni establecer superioridad general.';
        }
        $normal = array_column(array_values(array_filter($scope['findings'], fn ($finding) => $finding['type'] !== 'research_gap')), 'id');
        $mandatory = array_column(array_values(array_filter($scope['protected_context'], fn ($context) => $context['mandatory'])), 'id');
        $blocks = [self::block($scope, 1, $text, ['C03', 'C06'], $normal, $mandatory)];
        $blocks[] = self::block($scope, 2,
            'La comparación debe leerse a la luz de los métodos y las limitaciones documentadas. La evidencia de cohortes acotadas y sin medidas de dispersión limita la interpretación de precisión y significación; no permite convertir diferencias observadas en conclusiones generales de eficacia.',
            ['C03', 'C07']);
        $gaps = array_values(array_filter($scope['findings'], fn ($finding) => $finding['type'] === 'research_gap'));
        if ($gaps !== []) {
            $gapText = '';
            foreach ($gaps as $gap) {
                if ($gap['gap_origin'] === 'declared') {
                    $declaration = preg_replace('/\ABrecha declarada[^:]*:\s*/u', '', $gap['description']);
                    $marker = '['.$labels[$gap['related_document_refs'][0]].']';
                    $gapText .= 'Como agenda explícita '.$marker.', se declara: '.$declaration.' ';
                } else {
                    $gapText .= 'Por contraste, la brecha inferida a partir de las limitaciones compartidas se mantiene como propuesta acotada a este conjunto, sin atribuirla a los autores ni presumir ausencia en toda la literatura. ';
                }
            }
            $gapText .= 'El trabajo pendiente no constituye evidencia de resultados futuros o de poblaciones todavía no estudiadas.';
            $blocks[] = self::block($scope, 3, $gapText, ['C09'], array_column($gaps, 'id'));
        }

        return $blocks;
    }

    public static function unitP3(): array
    {
        $p2 = P3Fixtures::unitP2();
        $docs = $p2['p1_results'];
        $rows = [P2Fixtures::row([$docs[1]], ['C09'], ['type' => 'research_gap', 'gap_origin' => 'declared', 'gap_category' => 'knowledge']),
            P2Fixtures::row($docs, ['C03', 'C07'], ['type' => 'research_gap', 'gap_origin' => 'inferred', 'gap_category' => 'methodological'])];
        $gaps = (new P2ResultValidator)->evaluate(json_encode($rows, JSON_THROW_ON_ERROR), $docs)['findings'];
        foreach ($gaps as $index => $gap) {
            $gap['id'] = 'finding:gap:'.$index;
            $p2['findings'][] = $gap;
        }
        $plan = P3Fixtures::model(P3Fixtures::input($p2));
        $p3 = (new P3ResultValidator)->evaluate(json_encode($plan, JSON_THROW_ON_ERROR), $p2);
        $axes = [];
        foreach ($plan['axes'] as $index => $axis) {
            $axes[] = ['id' => 'axis:'.$index, ...$axis];
        }

        return ['p2_result' => $p2, 'planned_axes' => $axes, ...$p3];
    }

    public static function envelope(array $blocks): array
    {
        return EvidenceRetrievalFixtures::response([], json_encode($blocks, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    public static function fake(AnalysisRun $run, ?\Closure $changeP4 = null, ?\Closure $changeP3 = null): void
    {
        $retrievals = [];
        foreach ($run->runDocuments as $selected) {
            $retrievals[$selected->fileSearch->remote_document_name] = P1Fixtures::retrieval($run, $selected->id);
        }
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['https://generativelanguage.googleapis.com/v1/interactions' => function ($request) use ($retrievals, $changeP4, $changeP3) {
            if (! isset($request['response_format'])) {
                foreach ($retrievals as $name => $retrieval) {
                    if (str_contains($request['input'], 'solo del recurso '.$name.'.')) {
                        return Http::response($retrieval);
                    }
                }
                throw new \LogicException('Unexpected retrieval.');
            }
            $input = json_decode($request['input'], true, 64, JSON_THROW_ON_ERROR);
            if (($request['system_instruction'] ?? null) === P4Prompt::INSTRUCTION) {
                $blocks = self::model($input);

                return $changeP4 === null ? Http::response(self::envelope($blocks)) : $changeP4($blocks, $input, $request);
            }
            if (($request['system_instruction'] ?? null) === P3Prompt::INSTRUCTION) {
                $plan = P3Fixtures::model($input);

                return $changeP3 === null ? Http::response(P3Fixtures::envelope($plan)) : $changeP3($plan, $input);
            }
            if (isset($input['documents'])) {
                return Http::response(P1Fixtures::envelope(P2Fixtures::model($input)));
            }

            return Http::response(P1Fixtures::envelope(P1Fixtures::model($input)));
        }]);
    }
}
