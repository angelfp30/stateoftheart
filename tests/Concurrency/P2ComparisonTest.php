<?php

use App\Models\AnalysisRun;
use App\Models\User;
use App\Services\Comparison\P2Prompt;
use App\Services\Comparison\SimulatedP2Comparison;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;
use Tests\Support\EvidenceRetrievalFixtures;
use Tests\Support\P1Fixtures;
use Tests\Support\P2Fixtures;
use Tests\Support\PdfFixtureFactory;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(DatabaseMigrations::class);

afterEach(fn () => Date::setTestNow(null));

test('P2 reuses frozen structured P1 and retains documentary findings for P3 without selecting or rewriting P1', function () {
    [$run, $preparation] = EvidenceRetrievalFixtures::ready(P1Fixtures::samples());
    $runBefore = $run->getAttributes();
    $preparationBefore = $preparation->getAttributes();
    P2Fixtures::fake($run);
    $service = new SimulatedP2Comparison;
    $p1 = $service->prepare($run->project->user, $run, 'gemini-4-hydrogen');
    $hash = hash('sha256', json_encode($p1, JSON_THROW_ON_ERROR));
    Http::assertSentCount(10);
    $result = $service->handle($run->project->user, $run, 'gemini-4-hydrogen');
    Http::assertSentCount(11);
    expect($result['p1_inputs_sha256'])->toBe($hash)->and($result['p1_results'])->toBe($p1)
        ->and($result['stage'])->toBe('P2')->and($result['schema_valid'])->toBeTrue()
        ->and($result['simulation_only'])->toBeTrue()->and($result['candidate_count'])->toBeGreaterThan(0)
        ->and($result['scientific_verification'])->toBe('not_performed')
        ->and($run->fresh()->getAttributes())->toBe($runBefore)
        ->and($preparation->fresh()->getAttributes())->toBe($preparationBefore)
        ->and(config('file_search.allow_real'))->toBeFalse()->and(config('gemini.allow_real'))->toBeFalse();
    foreach ($result['findings'] as $finding) {
        expect($finding['run_id'])->toBe($run->id)->and($finding['id'])->toHaveLength(64)
            ->and($finding['relation_confirmed'])->toBeFalse()
            ->and(array_key_exists('selected', $finding))->toBeFalse();
    }
    Http::assertSent(function ($request) use ($run) {
        if (($request['system_instruction'] ?? null) !== P2Prompt::INSTRUCTION) {
            return false;
        }
        $input = json_decode($request['input'], true, 64, JSON_THROW_ON_ERROR);
        expect($input['run_id'])->toBe($run->id)->and($input['documents'])->toHaveCount(5)
            ->and($request['store'])->toBeFalse()->and($request['background'])->toBeFalse()
            ->and(isset($request['tools']))->toBeFalse()
            ->and($request->hasHeader('x-goog-api-key'))->toBeFalse();
        expect(array_column($input['documents'][0]['availability'], 'availability', 'field_code')['C09'])->toBe('not_declared');
        foreach (['expected_fields', 'comparative_reference', 'expected_findings', 'source_pages'] as $forbidden) {
            expect(str_contains($request['input'], $forbidden))->toBeFalse();
        }

        return true;
    });

    if ($directory = getenv('EVIDENCE_CORPUS_PATH')) {
        // Read the oracle only AFTER all simulated calls, never in the model callback.
        $reference = json_decode(file_get_contents($directory.'/referencia_corpus.json'), true, 64, JSON_THROW_ON_ERROR);
        $byName = [];
        foreach ($run->runDocuments as $selected) {
            $byName[pathinfo($selected->original_name_snapshot, PATHINFO_FILENAME)] = 'document:'.$selected->document_id;
        }
        $findings = $result['findings'];
        $similarity = array_values(array_filter($findings, fn ($f) => $f['proposal']['type'] === 'similarity'))[0];
        expect($similarity['proposal']['related_document_refs'])->toBe([$byName['S01'], $byName['S02']])
            ->and($similarity['assessment'])->toBe('traceable');
        $opposition = array_values(array_filter($findings, fn ($f) => $f['proposal']['type'] === 'contradiction'))[0];
        expect($opposition['proposal']['related_document_refs'])->toBe([$byName['S01'], $byName['S02'], $byName['S03']])
            ->and($opposition['reason'])->toBe('opposition_requires_semantic_review');
        foreach ($reference['documents'] as $article) {
            $doc = array_values(array_filter($p1, fn ($doc) => $doc['document_ref'] === $byName[$article['id']]))[0];
            $fact = array_values(array_filter($doc['facts'], fn ($fact) => $fact['field_code'] === 'C06'))[0];
            expect($fact['accepted_value'])->toBe($article['expected_fields']['C06']['value']);
            if (in_array($article['id'], ['S01', 'S02'], true)) {
                expect(array_column($similarity['proposal']['comparison']['basis'], 'quote'))->toContain($article['expected_fields']['C06']['value']);
            }
            if (in_array($article['id'], ['S01', 'S02', 'S03'], true)) {
                expect(array_column($opposition['proposal']['comparison']['basis'], 'quote'))->toContain($article['expected_fields']['C06']['value']);
            }
        }
        $complementary = array_values(array_filter($findings, fn ($f) => $f['proposal']['comparison']['status'] === 'complementary'))[0];
        expect($complementary['proposal']['related_document_refs'])->toBe([$byName['S01'], $byName['S04']]);
        $notComparable = array_values(array_filter($findings, fn ($f) => $f['proposal']['comparison']['status'] === 'not_comparable'))[0];
        expect($notComparable['proposal']['related_document_refs'])->toBe([$byName['S01'], $byName['S05']]);
        $declared = array_values(array_filter($findings, fn ($f) => $f['proposal']['gap_origin'] === 'declared'))[0];
        expect($declared['proposal']['related_document_refs'])->toBe([$byName['S05']])
            ->and($declared['proposal']['description'])->toBe($reference['documents'][4]['expected_fields']['C09']['value'])
            ->and($declared['assessment'])->toBe('traceable');
        $inferred = array_values(array_filter($findings, fn ($f) => $f['proposal']['gap_origin'] === 'inferred'))[0];
        expect($inferred['proposal']['related_document_refs'])->toBe([$byName['S01'], $byName['S02']])
            ->and($inferred['proposal']['uncertainty_note'])->not->toBeNull();
        $path = storage_path('app/private/p2-comparison');
        if (! is_dir($path)) {
            mkdir($path, 0700, true);
        }
        file_put_contents($path.'/approved-corpus-results.json', json_encode([
            'corpus_id' => $reference['corpus_id'], 'reference_sha256' => hash_file('sha256', $directory.'/referencia_corpus.json'),
            'contrast' => ['similarity' => true, 'opposing_directions_pending_review' => true,
                'different_conditions' => true, 'non_identical_protocol' => true, 'declared_vs_inferred' => true],
            'result' => $result], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }
});

test('P2 does not expose rejected P1 proposals as facts or rewrite the original P1 assessments', function () {
    [$run] = EvidenceRetrievalFixtures::ready(P1Fixtures::samples());
    P2Fixtures::fake($run, function ($rows, $input) {
        foreach ($input['documents'] as $document) {
            expect(array_column($document['facts'], 'field_code'))->not->toContain('C06')
                ->and(array_column($document['availability'], 'field_code'))->not->toContain('C06');
        }

        return Http::response(P1Fixtures::envelope([]));
    }, function ($rows) {
        $rows[5]['value'] = 'Resultado inventado: 999999 puntos.';

        return P1Fixtures::envelope($rows);
    });
    $result = (new SimulatedP2Comparison)->handle($run->project->user, $run, 'gemini-4-hydrogen');
    expect($result['status'])->toBe('no_findings');
    foreach ($result['p1_results'] as $document) {
        expect($document['facts'][5]['assessment'])->toBe('unverifiable')
            ->and($document['facts'][5]['accepted_value'])->toBeNull()
            ->and($document['facts'][5]['proposal']['value'])->toContain('999999');
    }
});

test('P2 does not call comparison with no usable P1 characterization', function () {
    [$run] = EvidenceRetrievalFixtures::ready(P1Fixtures::samples());
    P2Fixtures::fake($run, fn () => throw new LogicException('P2 must not be called'),
        fn () => P1Fixtures::envelope([]));
    $result = (new SimulatedP2Comparison)->handle($run->project->user, $run, 'gemini-4-hydrogen');
    expect($result['error'])->toBe('insufficient_p1_documents')->and($result['request'])->toBeNull()
        ->and($result['candidate_count'])->toBe(0);
    Http::assertSentCount(10);
});

test('P2 rejects wrong owner and session rebinding before further HTTP', function () {
    [$run] = EvidenceRetrievalFixtures::ready(P1Fixtures::samples());
    P2Fixtures::fake($run);
    $service = new SimulatedP2Comparison;
    expect(fn () => $service->prepare(User::factory()->create(), $run, 'gemini-4-hydrogen'))->toThrow(AuthorizationException::class);
    Http::assertNothingSent();
    $p1 = $service->prepare($run->project->user, $run, 'gemini-4-hydrogen');
    $p1[0]['facts'] = [];
    expect($service->prepare($run->project->user, $run, 'gemini-4-hydrogen')[0]['facts'])->not->toBeEmpty();
    expect(fn () => $service->handle($run->project->user, $run, 'different-model'))->toThrow(LogicException::class);
    Http::assertSentCount(10);
});

test('P2 revalidates all retained P1 inputs before and after comparison', function () {
    [$run, $preparation] = EvidenceRetrievalFixtures::ready(P1Fixtures::samples());
    P2Fixtures::fake($run, function () use ($preparation) {
        $preparation->forceFill(['cleanup_status' => 'pending'])->save();

        return Http::response(P1Fixtures::envelope([]));
    });
    $service = new SimulatedP2Comparison;
    $service->prepare($run->project->user, $run, 'gemini-4-hydrogen');
    expect(fn () => $service->handle($run->project->user, $run, 'gemini-4-hydrogen'))->toThrow(LogicException::class);
    Http::assertSentCount(11);
    expect(fn () => $service->handle($run->project->user, $run, 'gemini-4-hydrogen'))->toThrow(LogicException::class);
    Http::assertSentCount(11);
});

test('P2 refuses open transports, production, and stray request exemptions', function () {
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake();
    config(['file_search.allow_real' => false, 'gemini.allow_real' => false]);
    $service = new SimulatedP2Comparison;
    foreach (['gemini.allow_real', 'file_search.allow_real'] as $key) {
        config([$key => true]);
        expect(fn () => $service->handle(new User, new AnalysisRun, 'gemini-4-hydrogen'))->toThrow(LogicException::class);
        config([$key => false]);
    }
    app()->detectEnvironment(fn () => 'production');
    try {
        expect(fn () => $service->handle(new User, new AnalysisRun, 'gemini-4-hydrogen'))->toThrow(LogicException::class);
    } finally {
        app()->detectEnvironment(fn () => 'testing');
    }
    Http::allowStrayRequests(['https://generativelanguage.googleapis.com/*']);
    expect(fn () => $service->handle(new User, new AnalysisRun, 'gemini-4-hydrogen'))->toThrow(LogicException::class);
    Http::assertNothingSent();
});

test('P2 preserves malformed responses and uncertain HTTP outcomes without retrying', function () {
    [$run] = EvidenceRetrievalFixtures::ready(P1Fixtures::samples());
    P2Fixtures::fake($run);
    $service = new SimulatedP2Comparison;
    $service->prepare($run->project->user, $run, 'gemini-4-hydrogen');
    $cases = [
        'invalid_response_envelope' => fn ($rows) => Http::response(array_replace(P1Fixtures::envelope($rows), ['model' => 'other-model'])),
        'response_not_completed' => fn ($rows) => Http::response(array_replace(P1Fixtures::envelope($rows), ['status' => 'incomplete'])),
        'invalid_response_steps' => fn ($rows) => Http::response(array_replace(P1Fixtures::envelope($rows), ['tools' => [['type' => 'file_search']]])),
        'invalid_response_content' => function ($rows) {
            $body = P1Fixtures::envelope($rows);
            $body['steps'][0]['content'][0]['annotations'] = [['type' => 'file_citation']];

            return Http::response($body);
        },
        'invalid_json' => fn () => Http::response(EvidenceRetrievalFixtures::response([], '{broken')),
        'response_size_limit' => fn () => Http::response(str_repeat('x', 2 * 1024 * 1024 + 1)),
        'http_failure' => fn () => Http::response(['error' => 'synthetic'], 503),
        'transport_outcome_unknown' => fn () => Http::failedConnection(),
    ];
    foreach ($cases as $error => $response) {
        P2Fixtures::fake($run, $response);
        $result = $service->handle($run->project->user, $run, 'gemini-4-hydrogen');
        expect($result['error'])->toBe($error)->and($result['candidate_count'])->toBe(0)
            ->and($result['findings'])->toBe([]);
        Http::assertSentCount(1);
    }
});

test('P2 permits a declared gap when only one article has a usable fact', function () {
    $samples = [];
    foreach (range(1, 5) as $index) {
        $samples['edge'.$index] = ['bytes' => PdfFixtureFactory::scientificText(
            $index === 1 ? 'Brecha declarada EDGE: estudiar retención.' : 'Sin caracterización recuperable para esta prueba. Identidad '.$index.'.')];
    }
    [$run] = EvidenceRetrievalFixtures::ready($samples);
    P2Fixtures::fake($run, function ($rows, $input) {
        $doc = array_values(array_filter($input['documents'], fn ($document) => count($document['facts']) > 0))[0];
        $row = P2Fixtures::row([$doc], ['C09'], ['type' => 'research_gap',
            'description' => 'Brecha declarada EDGE: estudiar retención.', 'gap_origin' => 'declared', 'gap_category' => 'knowledge']);

        return Http::response(P1Fixtures::envelope([$row]));
    }, fn ($rows) => P1Fixtures::envelope(array_values(array_filter($rows, fn ($row) => $row['field_code'] === 'C09' && $row['availability'] === 'present'))));
    $result = (new SimulatedP2Comparison)->handle($run->project->user, $run, 'gemini-4-hydrogen');
    expect($result['schema_valid'])->toBeTrue()->and($result['candidate_count'])->toBe(1)
        ->and($result['findings'][0]['proposal']['related_document_refs'])->toHaveCount(1);
    Http::assertSentCount(11);
});
