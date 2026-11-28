<?php

namespace Tests\Support;

use App\Models\AnalysisRun;
use App\Services\Claims\P6Prompt;
use App\Services\Comparison\P2Prompt;
use App\Services\Selection\P3Prompt;
use App\Services\Utilization\P5Prompt;
use App\Services\Writing\P4Prompt;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;

final class ScientificFixtures
{
    public static function ready(int $count = 5, ?\Closure $beforeRun = null): array
    {
        $samples = P1Fixtures::samples();
        if ($count !== 5) {
            $samples = [];
            for ($i = 1; $i <= $count; $i++) {
                $text = 'Contexto: Campus ficticio. País no declarado. Población: estudiantes ficticios de programación. '
                    .'Método: ensayo sintético; 80 estudiantes, 40 de intervención y 40 de control. Protocolo TEST-1. '
                    .'Base común: seis semanas. Objetivo: comparar el desempeño con una intervención ficticia. '
                    .'Resultado principal T'.$i.': mejora de '.$i.' puntos. '
                    .'Limitaciones: una cohorte y sin dispersión. El diseño es ficticio. '
                    .'No se formula una brecha de investigación explícita en este documento. '
                    .'Trabajo futuro: no se propone una agenda explícita adicional. La ausencia de mediciones no es una brecha declarada.';
                $samples['T'.$i] = ['bytes' => PdfFixtureFactory::scientificText($text)];
            }
        }
        config(['file_search.simulate_scientific_preparation' => $count !== 5]);
        $ready = EvidenceRetrievalFixtures::ready($samples, beforeRun: $beforeRun);
        self::fake($ready[0]);

        return $ready;
    }

    public static function fake(AnalysisRun $run, ?\Closure $before = null): void
    {
        $retrievals = [];
        foreach ($run->runDocuments as $selected) {
            $retrievals[$selected->fileSearch->remote_document_name] = P1Fixtures::retrieval($run, $selected->id);
        }
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['https://generativelanguage.googleapis.com/v1/interactions' => function ($request) use ($retrievals, $before) {
            if ($before !== null && ($override = $before($request)) !== null) {
                return $override;
            }
            if (! isset($request['response_format'])) {
                foreach ($retrievals as $name => $retrieval) {
                    if (str_contains($request['input'], 'solo del recurso '.$name.'.')) {
                        return Http::response($retrieval);
                    }
                }
                throw new \LogicException('Unexpected retrieval.');
            }
            $input = json_decode($request['input'], true, 512, JSON_THROW_ON_ERROR);
            $instruction = $request['system_instruction'];
            $result = match ($instruction) {
                P6Prompt::INSTRUCTION => P6Fixtures::model($input),
                P5Prompt::INSTRUCTION => P5Fixtures::model($input),
                P4Prompt::INSTRUCTION => P4Fixtures::model($input),
                P3Prompt::INSTRUCTION => P3Fixtures::model($input),
                P2Prompt::INSTRUCTION => P2Fixtures::model($input),
                default => P1Fixtures::model($input),
            };

            return Http::response(P1Fixtures::envelope($result));
        }]);
    }
}
