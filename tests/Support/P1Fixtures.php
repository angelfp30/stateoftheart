<?php

namespace Tests\Support;

use App\Models\AnalysisRun;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Smalot\PdfParser\Parser;

/** A deterministic model stand-in, not scientific model validation or a production extractor. */
final class P1Fixtures
{
    public static function samples(): array
    {
        if (getenv('EVIDENCE_CORPUS_PATH')) {
            return EvidenceRetrievalFixtures::corpus();
        }
        $samples = [];
        for ($index = 1; $index <= 5; $index++) {
            $text = 'Contexto: Campus ficticio. País no declarado. Población: estudiantes ficticios de programación. '
                .'Método: ensayo sintético; 80 estudiantes, 40 de intervención y 40 de control. Protocolo TEST-1. '
                .'Base común: seis semanas. Objetivo: comparar el desempeño con una intervención ficticia. '
                .'Resultado principal T'.$index.': mejora de '.$index.' puntos. '
                .'Limitaciones: una cohorte y sin dispersión. El diseño es ficticio. '
                .'No se formula una brecha de investigación explícita en este documento. '
                .'Trabajo futuro: no se propone una agenda explícita adicional. La ausencia de mediciones no es una brecha declarada.';
            $samples['T'.$index] = ['bytes' => PdfFixtureFactory::scientificText($text)];
        }

        return $samples;
    }

    public static function retrieval(AnalysisRun $run, int $selectedId): array
    {
        $selected = $run->runDocuments()->findOrFail($selectedId);
        $bytes = Storage::disk('documents')->get($selected->document->private_path);
        $pages = (new Parser)->parseContent($bytes)->getPages();
        $annotations = [];
        foreach ($pages as $index => $page) {
            $annotations[] = ['type' => 'file_citation', 'file_name' => $selected->fileSearch->remote_document_name,
                'source' => self::normalize($page->getText()), 'page_number' => $index + 1];
        }

        return EvidenceRetrievalFixtures::response($annotations);
    }

    /** Simulated model output derives only from the request evidence, never the local oracle. */
    public static function model(array $input): array
    {
        $patterns = [
            'C01' => '/(Contexto: .*?)(?= Población:)/u',
            'C02' => '/(Objetivo: [^.]+\.)/u',
            'C03' => '/(Método: .*?)(?= Base común:)/u',
            'C04' => '/(Población: .*?)(?= Método:)/u',
            'C05' => '/([0-9]+ estudiantes, [0-9]+ de intervención y [0-9]+ de control\.)/u',
            'C06' => '/(Resultado principal [^.]+\.)/u',
            'C07' => '/(Limitaciones: .*?)(?= No se formula una brecha| Brecha declarada)/u',
            'C08' => '/(Trabajo futuro(?: declarado)?: .*?)(?= La ausencia| La conectividad| Este documento| Recordatorio|$)/u',
            'C09' => '/(Brecha declarada [^.]+\.|No se formula una brecha [^.]+\.)/u',
        ];
        $rows = [];
        foreach ($patterns as $code => $pattern) {
            $row = ['document_ref' => $input['document_ref'], 'field_code' => $code, 'value' => null,
                'availability' => 'not_declared', 'evidence_refs' => [], 'uncertainty_note' => 'No hay respaldo recuperado suficiente.'];
            foreach ($input['evidence'] as $evidence) {
                if (preg_match($pattern, $evidence['fragment'], $match) !== 1) {
                    continue;
                }
                $negative = str_starts_with($match[1], 'No se formula') || str_starts_with($match[1], 'Trabajo futuro: no');
                $row = array_replace($row, ['value' => $negative ? null : trim($match[1]),
                    'availability' => $negative ? 'not_declared' : 'present',
                    'evidence_refs' => [$evidence['id']], 'uncertainty_note' => null]);
                break;
            }
            $rows[] = $row;
        }

        return $rows;
    }

    public static function envelope(array $rows): array
    {
        return EvidenceRetrievalFixtures::response([], json_encode($rows, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    public static function fake(array $retrieval, ?\Closure $change = null): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['https://generativelanguage.googleapis.com/v1/interactions' => function ($request) use ($retrieval, $change) {
            if (! isset($request['response_format'])) {
                return Http::response($retrieval);
            }
            $input = json_decode($request['input'], true, 64, JSON_THROW_ON_ERROR);
            $rows = self::model($input);

            return Http::response($change === null ? self::envelope($rows) : $change($rows, $input));
        }]);
    }

    private static function normalize(string $text): string
    {
        return trim(preg_replace('/[\s\p{Z}\x{FEFF}]+/u', ' ', $text) ?? '');
    }
}
