<?php

namespace Tests\Support;

use App\Models\AnalysisRun;
use App\Services\Comparison\P2ResultValidator;
use App\Services\Selection\P3Prompt;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;

/** A deterministic selection stand-in; no oracle or expected answer is consulted. */
final class P3Fixtures
{
    public static function model(array $input): array
    {
        $facts = [];
        foreach ($input['documents'] as $document) {
            foreach ($document['facts'] as $fact) {
                $facts[$fact['id']] = $fact;
            }
        }
        $valid = array_filter($facts, fn ($fact) => $fact['assessment'] === 'supported' && $fact['accepted_availability'] === 'present');
        $factDecisions = [];
        $selectedFacts = [];
        $selectedFindings = [];
        $evidence = [];
        foreach ($facts as $id => $fact) {
            $selected = isset($valid[$id]) && in_array($fact['field_code'], ['C03', 'C06', 'C07', 'C09'], true);
            $factDecisions[] = ['fact_ref' => $id, 'selected' => $selected,
                'reason_code' => $selected ? 'relevant' : (isset($valid[$id]) ? 'auxiliary' : 'insufficient'),
                'reason' => $selected ? 'Dato necesario para interpretar resultados, método, límites o agenda explícita del conjunto.'
                    : (isset($valid[$id]) ? 'Campo auxiliar conservado en P1; no es necesario repetirlo en el eje comparativo previsto.'
                        : 'El dato no tiene un valor presente aceptado; se conserva su evaluación original.'),
                'support_fact_refs' => isset($valid[$id]) ? [$id] : [], 'redundant_with' => null];
            if ($selected) {
                $selectedFacts[] = $id;
                $evidence = [...$evidence, ...$fact['evidence_refs']];
            }
        }
        $findingDecisions = [];
        foreach ($input['findings'] as $finding) {
            $selected = $finding['candidate_for_p3'];
            $findingDecisions[] = ['finding_ref' => $finding['id'], 'selected' => $selected,
                'reason_code' => $selected ? 'relevant' : 'unresolved',
                'reason' => $selected ? 'Aporta una relación al eje con respaldo trazable, conservando incertidumbre y alcance del corpus.'
                    : 'La relación requiere revisión semántica; sus direcciones y limitaciones permanecen como contexto protegido.',
                'support_fact_refs' => array_values(array_unique(array_filter(
                    array_column($finding['proposal']['comparison']['basis'], 'fact_ref'), fn ($ref) => isset($valid[$ref])))),
                'redundant_with' => null];
            if ($selected) {
                $selectedFindings[] = $finding['id'];
                $evidence = [...$evidence, ...$finding['proposal']['evidence_refs']];
            }
        }
        $axes = [];
        if ($selectedFacts !== [] || $selectedFindings !== []) {
            $axes[] = ['axis_ref' => 'comparative_context', 'title' => 'Resultados, condiciones y límites del conjunto',
                'purpose' => 'Planificar la comparación temática de resultados y condiciones sin afirmar equivalencia, causalidad o generalización.',
                'finding_refs' => $selectedFindings, 'fact_refs' => $selectedFacts,
                'evidence_refs' => array_values(array_unique($evidence)),
                'uncertainty_note' => 'Datos ficticios; conservar diferencias metodológicas, direcciones opuestas y ausencia de verificación semántica y científica.'];
        }

        return ['finding_decisions' => $findingDecisions, 'fact_decisions' => $factDecisions, 'axes' => $axes];
    }

    public static function unitP2(): array
    {
        $documents = P2Fixtures::unitDocuments();
        $rows = [P2Fixtures::row($documents, ['C03', 'C06', 'C07']),
            P2Fixtures::row($documents, ['C02', 'C03', 'C04', 'C05', 'C06', 'C07'], ['type' => 'contradiction'])];
        $result = (new P2ResultValidator)->evaluate(json_encode($rows, JSON_THROW_ON_ERROR), $documents);
        foreach ($result['findings'] as $index => &$finding) {
            $finding['id'] = 'finding:'.$index;
        }
        unset($finding);

        return ['p1_results' => $documents, ...$result];
    }

    public static function input(array $p2): array
    {
        return ['documents' => $p2['p1_results'], 'findings' => $p2['findings']];
    }

    public static function envelope(array $plan): array
    {
        return EvidenceRetrievalFixtures::response([], json_encode($plan, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    public static function fake(AnalysisRun $run, ?\Closure $changeP3 = null, ?\Closure $changeP2 = null): void
    {
        $retrievals = [];
        foreach ($run->runDocuments as $selected) {
            $retrievals[$selected->fileSearch->remote_document_name] = P1Fixtures::retrieval($run, $selected->id);
        }
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['https://generativelanguage.googleapis.com/v1/interactions' => function ($request) use ($retrievals, $changeP3, $changeP2) {
            if (! isset($request['response_format'])) {
                foreach ($retrievals as $name => $retrieval) {
                    if (str_contains($request['input'], 'solo del recurso '.$name.'.')) {
                        return Http::response($retrieval);
                    }
                }
                throw new \LogicException('Unexpected retrieval.');
            }
            $input = json_decode($request['input'], true, 64, JSON_THROW_ON_ERROR);
            if (($request['system_instruction'] ?? null) === P3Prompt::INSTRUCTION) {
                $plan = self::model($input);

                return $changeP3 === null ? Http::response(self::envelope($plan)) : $changeP3($plan, $input, $request);
            }
            if (isset($input['documents'])) {
                $rows = P2Fixtures::model($input);

                return $changeP2 === null ? Http::response(P1Fixtures::envelope($rows)) : $changeP2($rows, $input);
            }

            return Http::response(P1Fixtures::envelope(P1Fixtures::model($input)));
        }]);
    }
}
