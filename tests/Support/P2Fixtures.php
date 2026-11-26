<?php

namespace Tests\Support;

use App\Models\AnalysisRun;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;

/** Deterministic stand-in using only P2 request inputs; never reads the comparison oracle. */
final class P2Fixtures
{
    public static function row(array $documents, array $codes, array $changes = []): array
    {
        $basis = [];
        $refs = [];
        foreach ($documents as $document) {
            foreach ($document['facts'] as $fact) {
                if (in_array($fact['field_code'], $codes, true)) {
                    $basis[] = ['fact_ref' => $fact['id'], 'quote' => $fact['value']];
                    $refs = [...$refs, ...$fact['evidence_refs']];
                }
            }
        }

        return array_replace(['type' => 'similarity', 'description' => 'Coincidencia documental acotada a los estudios citados.',
            'justification' => 'Las bases citadas permiten examinar el diseño; la coincidencia no demuestra equivalencia de efectos.',
            'related_document_refs' => array_column($documents, 'document_ref'),
            'evidence_refs' => array_values(array_unique($refs)), 'gap_origin' => null, 'gap_category' => null,
            'uncertainty_note' => 'Corpus sintético; no se establece significación ni causalidad.',
            'comparison' => ['status' => 'comparable', 'basis' => $basis]], $changes);
    }

    public static function model(array $input): array
    {
        $documents = $input['documents'];
        $rows = [];
        if (count($documents) < 2) {
            return [];
        }
        $rows[] = self::row(array_slice($documents, 0, 2), ['C02', 'C03', 'C04', 'C05', 'C06', 'C07']);
        $rows[] = self::row(array_slice($documents, 0, 2), ['C03', 'C06', 'C07'], [
            'type' => 'difference', 'description' => 'Las magnitudes reportadas difieren; esa diferencia no establece contradicción.',
            'justification' => 'Los resultados se conservan por artículo sin equiparar magnitudes ni afirmar superioridad universal.',
        ]);
        $negative = array_values(array_filter($documents, fn ($doc) => self::has($doc, 'C06', 'reducción') || self::has($doc, 'C06', '-3')));
        if ($negative !== []) {
            $rows[] = self::row([$documents[0], $documents[1], $negative[0]], ['C02', 'C03', 'C04', 'C05', 'C06', 'C07'], [
                'type' => 'contradiction', 'description' => 'Direcciones opuestas en el resultado inmediato bajo un protocolo común.',
                'justification' => 'Se contrastan dirección, desenlace y condiciones de los pasajes citados; el mecanismo no está demostrado.',
            ]);
        }
        foreach (array_slice($documents, 2) as $document) {
            if (self::has($document, 'C03', 'P-DIF') || self::has($document, 'C03', 'P-CONEX')) {
                $row = self::row([$documents[0], $document], ['C02', 'C03', 'C06', 'C07'], [
                    'type' => 'difference', 'description' => 'Condiciones de intervención distintas aportan información complementaria.',
                    'justification' => 'El cambio de protocolo impide tratar este resultado como réplica idéntica o atribuirlo a un único factor.',
                ]);
                $row['comparison']['status'] = self::has($document, 'C03', 'P-CONEX') ? 'not_comparable' : 'complementary';
                $rows[] = $row;
            }
        }
        foreach ($documents as $document) {
            foreach ($document['facts'] as $fact) {
                if ($fact['field_code'] === 'C09') {
                    $rows[] = self::row([$document], ['C09'], ['type' => 'research_gap',
                        'description' => $fact['value'], 'justification' => 'Declaración explícita del artículo citado; no es un resultado de seguimiento.',
                        'gap_origin' => 'declared', 'gap_category' => 'knowledge']);
                }
            }
        }
        $rows[] = self::row(array_slice($documents, 0, 2), ['C03', 'C07'], [
            'type' => 'research_gap', 'description' => 'Las limitaciones compartidas motivan una brecha metodológica circunscrita al conjunto citado.',
            'justification' => 'Las limitaciones presentes en ambos artículos justifican proponer diseños que amplíen su alcance; no se presume ausencia en toda la literatura.',
            'gap_origin' => 'inferred', 'gap_category' => 'methodological',
        ]);

        return $rows;
    }

    private static function has(array $document, string $code, string $text): bool
    {
        return count(array_filter($document['facts'], fn ($fact) => $fact['field_code'] === $code && str_contains($fact['value'], $text))) > 0;
    }

    /** Route retrieval, P1 and P2 separately. Oracles are not captured by this closure. */
    public static function fake(AnalysisRun $run, ?\Closure $changeP2 = null, ?\Closure $changeP1 = null): void
    {
        $retrievals = [];
        foreach ($run->runDocuments as $selected) {
            $retrievals[$selected->fileSearch->remote_document_name] = P1Fixtures::retrieval($run, $selected->id);
        }
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['https://generativelanguage.googleapis.com/v1/interactions' => function ($request) use ($retrievals, $changeP2, $changeP1) {
            if (! isset($request['response_format'])) {
                foreach ($retrievals as $name => $retrieval) {
                    if (str_contains($request['input'], 'solo del recurso '.$name.'.')) {
                        return Http::response($retrieval);
                    }
                }
                throw new \LogicException('Unexpected retrieval request.');
            }
            $input = json_decode($request['input'], true, 64, JSON_THROW_ON_ERROR);
            if (isset($input['documents'])) {
                $rows = self::model($input);

                return $changeP2 === null ? Http::response(P1Fixtures::envelope($rows)) : $changeP2($rows, $input, $request);
            }
            $rows = P1Fixtures::model($input);

            return Http::response($changeP1 === null ? P1Fixtures::envelope($rows) : $changeP1($rows, $input));
        }]);
    }

    /** Minimal trusted input for unit cases, independent from model output. */
    public static function unitDocuments(): array
    {
        $documents = [];
        foreach ([10, 20] as $id) {
            $facts = [];
            $evidence = [];
            foreach (['C02', 'C03', 'C04', 'C05', 'C06', 'C07', 'C09'] as $code) {
                $value = match ($code) {
                    'C06' => 'Resultado: mejora de 18 puntos.',
                    'C09' => 'Brecha declarada: estudiar retención.',
                    default => $code.': declaración sintética.',
                };
                $ref = 'evidence:'.$id.':'.$code;
                $facts[] = ['id' => 'fact:'.$id.':'.$code, 'field_code' => $code,
                    'document_id' => $id, 'run_document_id' => $id + 1,
                    'proposal' => ['document_ref' => 'document:'.$id],
                    'assessment' => 'supported', 'accepted_availability' => 'present',
                    'accepted_value' => $value, 'value' => $value, 'evidence_refs' => [$ref]];
                $evidence[] = ['id' => $ref, 'status' => 'attributable', 'fragment' => $value,
                    'document_id' => $id, 'run_document_id' => $id + 1];
            }
            $documents[] = ['document_ref' => 'document:'.$id, 'facts' => $facts, 'evidence' => $evidence];
        }

        return $documents;
    }
}
