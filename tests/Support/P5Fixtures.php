<?php

namespace Tests\Support;

use App\Models\AnalysisRun;
use App\Services\Selection\P3Prompt;
use App\Services\Utilization\P5Prompt;
use App\Services\Writing\P4Prompt;
use App\Services\Writing\P4ResultValidator;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;

/** Request-only stand-in, independent of the oracle and of the utilization validator. */
final class P5Fixtures
{
    public static function row(string $ref, string $type = 'fact', string $status = 'not_used', ?string $block = null, ?string $text = null): array
    {
        return ['source_type' => $type, 'source_ref' => $ref, 'usage_status' => $status,
            'block_ref' => $block, 'matched_text' => $text,
            'explanation' => 'Propuesta simulada; revisar correspondencia y alcance parcial, sin certificar verdad.'];
    }

    public static function unitP4(): array
    {
        $p3 = ['id' => 'p3-unit', ...P4Fixtures::unitP3()];
        $scope = (new P4ResultValidator)->project($p3);
        $blocks = P4Fixtures::model($scope);
        foreach ($blocks as $index => &$block) {
            $block['id'] = 'block:'.$index;
        }
        unset($block);

        return ['id' => 'p4-unit', 'p3_result' => $p3, 'writing_scope' => $scope,
            'writing_blocks' => $blocks, 'blocks_sha256' => hash('sha256', json_encode($blocks, JSON_THROW_ON_ERROR))];
    }

    public static function model(array $input): array
    {
        $rows = [];
        $labels = [];
        foreach ($input['sources'] as $source) {
            if ($source['source_type'] === 'fact') {
                $doc = $source['source']['proposal']['document_ref'];
                if (! isset($labels[$doc])) {
                    $labels[$doc] = 'D'.(count($labels) + 1);
                }
            }
        }
        foreach ($input['sources'] as $source) {
            $ref = $source['source_ref'];
            $type = $source['source_type'];
            $candidates = array_values(array_filter($input['writing_blocks'], function ($block) use ($ref, $type) {
                return $block['block_type'] === 'paragraph' && ($type === 'fact'
                    ? in_array($ref, $block['source_fact_refs'], true)
                    : in_array($ref, [...$block['related_finding_refs'], ...$block['context_refs']], true));
            }));
            if ($candidates === []) {
                $rows[] = self::row($ref, $type);

                continue;
            }
            $block = $candidates[0];
            $status = 'ambiguous';
            $text = $block['content'];
            if ($type === 'fact') {
                $value = $source['source']['accepted_value'];
                if (is_string($value) && $value !== '' && str_contains($text, $value)) {
                    $status = 'used';
                    $text = $value;
                } elseif ($source['source']['field_code'] === 'C06'
                    && preg_match('/(mejora|reducción) de ([0-9]+(?:[.,][0-9]+)?) puntos/u', $value ?? '', $number)) {
                    $marker = '['.$labels[$source['source']['proposal']['document_ref']].']';
                    $fragment = ($number[1] === 'reducción' ? 'reducción de ' : '').$number[2].' puntos '.$marker;
                    if (str_contains($text, $fragment)) {
                        $status = 'used';
                        $text = $fragment;
                    }
                }
            }
            $rows[] = self::row($ref, $type, $status, $block['id'], $text);
        }

        return $rows;
    }

    public static function fake(AnalysisRun $run, ?\Closure $changeP4 = null, ?\Closure $changeP3 = null, ?\Closure $changeP5 = null): void
    {
        $retrievals = [];
        foreach ($run->runDocuments as $selected) {
            $retrievals[$selected->fileSearch->remote_document_name] = P1Fixtures::retrieval($run, $selected->id);
        }
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['https://generativelanguage.googleapis.com/v1/interactions' => function ($request) use ($retrievals, $changeP4, $changeP3, $changeP5) {
            if (! isset($request['response_format'])) {
                foreach ($retrievals as $name => $retrieval) {
                    if (str_contains($request['input'], 'solo del recurso '.$name.'.')) {
                        return Http::response($retrieval);
                    }
                }
                throw new \LogicException('Unexpected retrieval.');
            }
            $input = json_decode($request['input'], true, 64, JSON_THROW_ON_ERROR);
            if (($request['system_instruction'] ?? null) === P5Prompt::INSTRUCTION) {
                $rows = self::model($input);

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
