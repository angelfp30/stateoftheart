<?php

use App\Models\AnalysisRun;
use App\Models\User;
use App\Services\Extraction\SimulatedP1Extraction;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;
use Tests\Support\EvidenceRetrievalFixtures;
use Tests\Support\P1Fixtures;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(DatabaseMigrations::class);

afterEach(fn () => Date::setTestNow(null));

test('P1 extracts C01 through C09 per article using documentary evidence without an oracle in the request', function () {
    [$run, $preparation] = EvidenceRetrievalFixtures::ready(P1Fixtures::samples());
    $beforeRun = $run->getAttributes();
    $beforePreparation = $preparation->getAttributes();
    $results = [];
    foreach ($run->runDocuments as $selected) {
        $retrieval = P1Fixtures::retrieval($run, $selected->id);
        $other = $run->runDocuments->first(fn ($document) => $document->id !== $selected->id);
        $foreign = P1Fixtures::retrieval($run, $other->id);
        $retrieval['steps'][0]['content'][0]['annotations'][] = $foreign['steps'][0]['content'][0]['annotations'][0];
        P1Fixtures::fake($retrieval);
        $result = app(SimulatedP1Extraction::class)->handle($run->project->user, $run, $selected->id, 'gemini-4-hydrogen');
        expect($result['status'])->toBe('supported')->and($result['schema_valid'])->toBeTrue()
            ->and($result['supported_count'])->toBe(9)->and($result['simulation_only'])->toBeTrue()
            ->and($result['scientific_verification'])->toBe('not_performed');
        foreach ($result['facts'] as $fact) {
            expect($fact['document_id'])->toBe($selected->document_id)
                ->and($fact['run_document_id'])->toBe($selected->id)->and($fact['evidence_refs'])->not->toBeEmpty();
            foreach ($fact['evidence_refs'] as $ref) {
                $source = array_values(array_filter($result['evidence'], fn ($item) => $item['id'] === $ref))[0];
                expect($source['document_id'])->toBe($selected->document_id)->and($source['status'])->toBe('attributable');
            }
        }
        Http::assertSentCount(2);
        Http::assertSent(function ($request) use ($selected) {
            if (! isset($request['response_format'])) {
                return false;
            }
            $input = json_decode($request['input'], true, 64, JSON_THROW_ON_ERROR);
            expect(array_keys($input))->toBe(['run_id', 'topic', 'run_document_id', 'document_ref', 'metadata', 'fields', 'evidence'])
                ->and($input['run_document_id'])->toBe($selected->id)
                ->and($request['store'])->toBeFalse()->and($request['background'])->toBeFalse()
                ->and(isset($request['tools']))->toBeFalse()->and($request->hasHeader('x-goog-api-key'))->toBeFalse()
                ->and(str_contains($request['input'], 'expected_fields'))->toBeFalse()
                ->and(str_contains($request['input'], 'source_pages'))->toBeFalse()
                ->and(str_contains($request['input'], 'comparative_reference'))->toBeFalse();

            return true;
        });
        $results[pathinfo($selected->original_name_snapshot, PATHINFO_FILENAME)] = $result;
    }
    expect($run->fresh()->getAttributes())->toBe($beforeRun)
        ->and($preparation->fresh()->getAttributes())->toBe($beforePreparation);
    // expected_fields is consulted only after extractor calls, exclusively for assertions.
    if ($directory = getenv('EVIDENCE_CORPUS_PATH')) {
        $reference = json_decode(file_get_contents($directory.'/referencia_corpus.json'), true, 64, JSON_THROW_ON_ERROR);
        $contrasts = [];
        foreach ($reference['documents'] as $article) {
            $result = $results[$article['id']];
            $byField = array_column($result['facts'], null, 'field_code');
            foreach ($article['expected_fields'] as $code => $expected) {
                $fact = $byField[$code];
                expect($fact['accepted_availability'])->toBe($expected['status']);
                $evidence = array_values(array_filter($result['evidence'], fn ($item) => in_array($item['id'], $fact['evidence_refs'], true)));
                expect(array_column($evidence, 'page_nullable'))->toContain($expected['page']);
                $contrasts[] = ['article' => $article['id'], 'field' => $code, 'availability_matches' => true, 'physical_page_matches' => true];
            }
            expect($byField['C06']['accepted_value'])->toBe($article['expected_fields']['C06']['value'])
                ->and($byField['C03']['accepted_value'])->toContain($article['protocol'])
                ->and($byField['C01']['accepted_value'])->toContain('País no declarado');
            preg_match_all('/\d+/u', $byField['C05']['accepted_value'], $counts);
            expect(array_map('intval', $counts[0]))->toBe([$reference['common_protocol']['sample_total'], $reference['common_protocol']['intervention_n'], $reference['common_protocol']['control_n']]);
            if ($article['id'] === 'S05') {
                expect($byField['C08']['accepted_value'])->toContain('retención a doce semanas')
                    ->and($byField['C09']['accepted_value'])->toBe($article['expected_fields']['C09']['value']);
            }
        }
        $path = storage_path('app/private/p1-extraction');
        if (! is_dir($path)) {
            mkdir($path, 0700, true);
        }
        file_put_contents($path.'/approved-corpus-results.json', json_encode(['corpus_id' => $reference['corpus_id'],
            'reference_sha256' => hash_file('sha256', $directory.'/referencia_corpus.json'),
            'contrast' => $contrasts, 'results' => $results], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }
});

test('P1 quarantines invented quantities, missing fields, foreign citations and malformed responses', function () {
    [$run] = EvidenceRetrievalFixtures::ready(P1Fixtures::samples());
    $selected = $run->runDocuments()->firstOrFail();
    $retrieval = P1Fixtures::retrieval($run, $selected->id);
    $cases = [
        'wrong_number' => function ($rows) {
            $rows[5]['value'] = 'Resultado principal: mejora de 999999 puntos.';

            return P1Fixtures::envelope($rows);
        },
        'unknown_citation' => function ($rows) {
            $rows[5]['evidence_refs'] = [str_repeat('0', 64)];

            return P1Fixtures::envelope($rows);
        },
        'foreign_document' => function ($rows) {
            $rows[5]['document_ref'] = 'document:999999';

            return P1Fixtures::envelope($rows);
        },
        'missing_field' => fn ($rows) => P1Fixtures::envelope(array_values(array_filter($rows, fn ($row) => $row['field_code'] !== 'C05'))),
        'invalid_json' => fn () => EvidenceRetrievalFixtures::response([], '{invalid'),
        'unexpected_property' => function ($rows) {
            $rows[5]['page'] = 1;

            return P1Fixtures::envelope($rows);
        },
        'wrong_model' => fn ($rows) => array_replace(P1Fixtures::envelope($rows), ['model' => 'foreign-model']),
        'incomplete' => fn ($rows) => array_replace(P1Fixtures::envelope($rows), ['status' => 'incomplete']),
    ];
    foreach ($cases as $name => $change) {
        P1Fixtures::fake($retrieval, $change);
        $result = app(SimulatedP1Extraction::class)->handle($run->project->user, $run, $selected->id, 'gemini-4-hydrogen');
        expect($result['status'])->toBe('needs_review');
        if (in_array($name, ['wrong_number', 'unknown_citation', 'foreign_document'], true)) {
            expect($result['facts'][5]['assessment'])->toBe('unverifiable')
                ->and($result['facts'][5]['accepted_value'])->toBeNull();
        } elseif ($name === 'missing_field') {
            expect($result['fields']['C05'])->toBe(['assessment' => 'insufficient', 'reason' => 'missing_field']);
        } else {
            expect($result['supported_count'])->toBe(0)->and($result['facts'])->toBe([]);
        }
        expect($result['response_body'])->not->toBeNull();
        Http::assertSentCount(2);
    }
});

test('P1 does not run a scientific call when retrieval is absent or has discordant pages', function () {
    [$run] = EvidenceRetrievalFixtures::ready(P1Fixtures::samples());
    $selected = $run->runDocuments()->firstOrFail();
    $badPage = P1Fixtures::retrieval($run, $selected->id);
    foreach ($badPage['steps'][0]['content'][0]['annotations'] as &$annotation) {
        $annotation['page_number'] = 999;
    }
    unset($annotation);
    foreach ([EvidenceRetrievalFixtures::response([], 'NOT_FOUND'), $badPage] as $retrieval) {
        P1Fixtures::fake($retrieval);
        $result = app(SimulatedP1Extraction::class)->handle($run->project->user, $run, $selected->id, 'gemini-4-hydrogen');
        expect($result['error'])->toBe('no_attributable_evidence')->and($result['request'])->toBeNull()
            ->and($result['fields']['C06']['assessment'])->toBe('insufficient')->and($result['facts'])->toBe([]);
        Http::assertSentCount(1);
    }
});

test('P1 enforces owner and exact selected document before HTTP', function () {
    [$run] = EvidenceRetrievalFixtures::ready(P1Fixtures::samples());
    $selected = $run->runDocuments()->firstOrFail();
    P1Fixtures::fake(P1Fixtures::retrieval($run, $selected->id));
    $service = app(SimulatedP1Extraction::class);
    expect(fn () => $service->handle(User::factory()->create(), $run, $selected->id, 'gemini-4-hydrogen'))->toThrow(AuthorizationException::class);
    expect(fn () => $service->handle($run->project->user, $run, 999999, 'gemini-4-hydrogen'))->toThrow(ModelNotFoundException::class);
    Http::assertNothingSent();
});

test('P1 revalidates the prepared store after the scientific HTTP call', function () {
    [$run, $preparation] = EvidenceRetrievalFixtures::ready(P1Fixtures::samples());
    $selected = $run->runDocuments()->firstOrFail();
    P1Fixtures::fake(P1Fixtures::retrieval($run, $selected->id), function ($rows) use ($preparation) {
        $preparation->forceFill(['cleanup_status' => 'pending'])->save();

        return P1Fixtures::envelope($rows);
    });
    expect(fn () => app(SimulatedP1Extraction::class)->handle($run->project->user, $run, $selected->id, 'gemini-4-hydrogen'))->toThrow(LogicException::class);
    Http::assertSentCount(2);
});

test('P1 refuses transport outside testing, open real flags and allowed stray URLs', function () {
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake();
    config(['file_search.allow_real' => false, 'gemini.allow_real' => false]);
    $service = app(SimulatedP1Extraction::class);
    foreach (['file_search.allow_real', 'gemini.allow_real'] as $key) {
        config([$key => true]);
        expect(fn () => $service->handle(new User, new AnalysisRun, 1, 'gemini-4-hydrogen'))->toThrow(LogicException::class);
        config([$key => false]);
    }
    app()->detectEnvironment(fn () => 'production');
    try {
        expect(fn () => $service->handle(new User, new AnalysisRun, 1, 'gemini-4-hydrogen'))->toThrow(LogicException::class);
    } finally {
        app()->detectEnvironment(fn () => 'testing');
    }
    Http::allowStrayRequests(['https://generativelanguage.googleapis.com/*']);
    expect(fn () => $service->handle(new User, new AnalysisRun, 1, 'gemini-4-hydrogen'))->toThrow(LogicException::class);
    Http::assertNothingSent();
});

test('P1 preserves HTTP failures and uncertain transport without automatic retries', function () {
    [$run] = EvidenceRetrievalFixtures::ready(P1Fixtures::samples());
    $selected = $run->runDocuments()->firstOrFail();
    $retrieval = P1Fixtures::retrieval($run, $selected->id);
    foreach (['http_failure', 'transport_outcome_unknown'] as $error) {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['https://generativelanguage.googleapis.com/v1/interactions' => function ($request) use ($retrieval, $error) {
            if (! isset($request['response_format'])) {
                return Http::response($retrieval);
            }

            return $error === 'http_failure' ? Http::response(['error' => ['status' => 'UNAVAILABLE']], 503) : Http::failedConnection();
        }]);
        $result = app(SimulatedP1Extraction::class)->handle($run->project->user, $run, $selected->id, 'gemini-4-hydrogen');
        expect($result['error'])->toBe($error)->and($result['supported_count'])->toBe(0)
            ->and($result['request'])->not->toBeNull()->and($result['facts'])->toBe([]);
        if ($error === 'http_failure') {
            expect($result['http_status'])->toBe(503)->and($result['response_body'])->not->toBeNull();
            Http::assertSentCount(2);
        } else {
            // Laravel records the attempted request with a null response for a failed connection.
            expect($result['http_status'])->toBeNull()->and($result['response_body'])->toBeNull();
            Http::assertSentCount(2);
        }
    }
});
