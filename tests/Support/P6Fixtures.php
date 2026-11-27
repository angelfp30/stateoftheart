<?php

namespace Tests\Support;

use App\Models\AnalysisRun;
use App\Services\Claims\P6Prompt;
use App\Services\Selection\P3Prompt;
use App\Services\Utilization\P5Prompt;
use App\Services\Utilization\P5ResultValidator;
use App\Services\Writing\P4Prompt;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;

/** Request-only stand-in. It never reads expected answers or calls the P6 validator. */
final class P6Fixtures
{
    public static function row(string $text, string $block = 'block:0', array $refs = [], string $status = 'absent', ?string $quote = null, array $findings = []): array
    {
        return ['claim_text' => $text, 'source_text' => $quote ?? $text, 'block_ref' => $block,
            'candidate_evidence_refs' => $refs, 'related_finding_refs' => $findings,
            'evidence_status' => $status, 'assessment_note' => 'Propuesta semántica simulada; revisar atribución, atomicidad, alcance y respaldo.'];
    }

    public static function unitP5(): array
    {
        $p4 = P5Fixtures::unitP4();
        foreach ($p4['p3_result']['p2_result']['p1_results'] as &$document) {
            $document['run_document_id'] = $document['facts'][0]['run_document_id'];
            $document['original_sha256'] = str_repeat('a', 64);
            foreach ($document['evidence'] as &$item) {
                $item['comparison'] = ['status' => 'page_matches', 'local_pages' => [2]];
                $item['page_nullable'] = 2;
            }
            unset($item);
        }
        unset($document);
        $scope = (new P5ResultValidator)->project($p4);

        return ['id' => 'p5-unit', 'p4_result' => $p4, 'technical_valid' => true,
            'usage_scope' => $scope, 'usage_matches' => []];
    }

    public static function model(array $input): array
    {
        $labels = array_column($input['documents'], 'document_ref', 'label');
        $rows = [];
        foreach ($input['writing_blocks'] as $block) {
            if ($block['block_type'] !== 'paragraph') {
                continue;
            }
            preg_match_all('/(?:(reducción de) )?([0-9]+(?:[.,][0-9]+)?) puntos (\[D[0-9]+\])/u', $block['content'], $matches, PREG_SET_ORDER);
            foreach ($matches as $match) {
                $doc = $labels[trim($match[3], '[]')] ?? null;
                $direction = $match[1] === '' ? 'mejora' : 'reducción';
                $needle = $direction.' de '.$match[2].' puntos';
                $refs = array_column(array_values(array_filter($input['evidence'], fn ($e) => $e['document_ref'] === $doc
                    && $e['reference_valid'] && str_contains($e['fragment'] ?? '', $needle))), 'id');
                $text = 'El estudio '.$match[3].' reporta una '.$direction.' de '.$match[2].' puntos.';
                $rows[] = self::row($text, $block['id'], $refs, $refs === [] ? 'absent' : 'sufficient', $match[0]);
            }
            foreach (preg_split('/(?<=[.;])\s+/u', $block['content'], -1, PREG_SPLIT_NO_EMPTY) ?: [] as $segment) {
                if (preg_match('/[0-9]+(?:[.,][0-9]+)? puntos \[D[0-9]+\]/u', $segment) === 1) {
                    // Numeric atomic propositions above do not certify the remaining sentence's coverage.
                    continue;
                }
                $refs = array_values(array_filter($block['citation_refs'], fn ($ref) => in_array($ref, array_column($input['evidence'], 'id'), true)));
                $rows[] = self::row($segment, $block['id'], $refs, $refs === [] ? 'absent' : 'ambiguous', findings: $block['related_finding_refs']);
            }
        }

        return $rows;
    }

    public static function fake(AnalysisRun $run, ?\Closure $changeP4 = null, ?\Closure $changeP3 = null, ?\Closure $changeP5 = null, ?\Closure $changeP6 = null): void
    {
        $retrievals = [];
        foreach ($run->runDocuments as $selected) {
            $retrievals[$selected->fileSearch->remote_document_name] = P1Fixtures::retrieval($run, $selected->id);
        }
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['https://generativelanguage.googleapis.com/v1/interactions' => function ($request) use ($retrievals, $changeP4, $changeP3, $changeP5, $changeP6) {
            if (! isset($request['response_format'])) {
                foreach ($retrievals as $name => $retrieval) {
                    if (str_contains($request['input'], 'solo del recurso '.$name.'.')) {
                        return Http::response($retrieval);
                    }
                }
                throw new \LogicException('Unexpected retrieval.');
            }
            $input = json_decode($request['input'], true, 64, JSON_THROW_ON_ERROR);
            if (($request['system_instruction'] ?? null) === P6Prompt::INSTRUCTION) {
                $rows = self::model($input);

                return $changeP6 === null ? Http::response(P4Fixtures::envelope($rows)) : $changeP6($rows, $input, $request);
            }
            if (($request['system_instruction'] ?? null) === P5Prompt::INSTRUCTION) {
                $rows = P5Fixtures::model($input);

                return $changeP5 === null ? Http::response(P4Fixtures::envelope($rows)) : $changeP5($rows, $input, $request);
            }
            if (($request['system_instruction'] ?? null) === P4Prompt::INSTRUCTION) {
                $blocks = P4Fixtures::model($input);

                return $changeP4 === null ? Http::response(P4Fixtures::envelope($blocks)) : $changeP4($blocks, $input, $request);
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
