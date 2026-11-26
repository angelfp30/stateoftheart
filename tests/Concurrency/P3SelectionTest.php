<?php

use App\Models\AnalysisRun;
use App\Models\User;
use App\Services\Selection\P3Prompt;
use App\Services\Selection\SimulatedP3Selection;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Tests\Support\EvidenceRetrievalFixtures;
use Tests\Support\P1Fixtures;
use Tests\Support\P3Fixtures;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(DatabaseMigrations::class);

afterEach(fn () => Date::setTestNow(null));

test('P3 freezes comparative evidence selection with immutable P1 P2 and preserves counterevidence for P4', function () {
    [$run, $preparation] = EvidenceRetrievalFixtures::ready(P1Fixtures::samples());
    $beforeRun = $run->getAttributes();
    $beforePreparation = $preparation->getAttributes();
    P3Fixtures::fake($run);
    $service = new SimulatedP3Selection;
    $p2 = $service->prepare($run->project->user, $run, 'gemini-4-hydrogen');
    $inputHash = hash('sha256', json_encode($p2, JSON_THROW_ON_ERROR));
    Http::assertSentCount(11);
    $result = $service->handle($run->project->user, $run, 'gemini-4-hydrogen');
    Http::assertSentCount(12);
    expect($result)->toMatchArray(['stage' => 'P3', 'simulation_only' => true, 'frozen' => true,
        'ready_for_p4' => true, 'semantic_review' => 'required', 'scientific_verification' => 'not_performed'])
        ->and($result['p2_result'])->toBe($p2)->and($result['p1_p2_inputs_sha256'])->toBe($inputHash)
        ->and($run->fresh()->getAttributes())->toBe($beforeRun)
        ->and($preparation->fresh()->getAttributes())->toBe($beforePreparation)
        ->and(config('file_search.allow_real'))->toBeFalse()->and(config('gemini.allow_real'))->toBeFalse();
    $copy = $result;
    $copy['selection_snapshot']['axes'] = [];
    $same = $service->handle($run->project->user, $run, 'gemini-4-hydrogen');
    expect($same)->toBe($result);
    Http::assertSentCount(12);
    foreach ($result['planned_axes'] as $axis) {
        expect($axis['id'])->toHaveLength(64)->and($axis['run_id'])->toBe($run->id)
            ->and(array_key_exists('content', $axis))->toBeFalse();
    }
    Http::assertSent(function ($request) {
        if (($request['system_instruction'] ?? null) !== P3Prompt::INSTRUCTION) {
            return false;
        }
        $input = json_decode($request['input'], true, 64, JSON_THROW_ON_ERROR);
        expect($input['documents'])->toHaveCount(5)->and($request['store'])->toBeFalse()
            ->and($request['background'])->toBeFalse()->and(isset($request['tools']))->toBeFalse()
            ->and($request->hasHeader('x-goog-api-key'))->toBeFalse();
        foreach (['expected_fields', 'comparative_reference', 'expected_findings', 'source_pages'] as $forbidden) {
            expect(str_contains($request['input'], $forbidden))->toBeFalse();
        }

        return true;
    });

    if ($directory = getenv('EVIDENCE_CORPUS_PATH')) {
        // The independent oracle is consulted only AFTER model calls.
        $reference = json_decode(file_get_contents($directory.'/referencia_corpus.json'), true, 64, JSON_THROW_ON_ERROR);
        $names = [];
        foreach ($run->runDocuments as $selected) {
            $names[pathinfo($selected->original_name_snapshot, PATHINFO_FILENAME)] = 'document:'.$selected->document_id;
        }
        $decisions = array_column($result['selection_snapshot']['fact_decisions'], null, 'fact_ref');
        $contrasts = [];
        foreach ($reference['documents'] as $article) {
            $doc = array_values(array_filter($p2['p1_results'], fn ($doc) => $doc['document_ref'] === $names[$article['id']]))[0];
            $facts = array_column($doc['facts'], null, 'field_code');
            foreach (['C03', 'C06', 'C07'] as $code) {
                expect($decisions[$facts[$code]['id']]['selected'])->toBeTrue();
                foreach ($facts[$code]['evidence_refs'] as $ref) {
                    expect($result['planned_axes'][0]['evidence_refs'])->toContain($ref);
                }
            }
            expect($facts['C06']['accepted_value'])->toBe($article['expected_fields']['C06']['value'])
                ->and($decisions[$facts['C01']['id']]['selected'])->toBeFalse()
                ->and($decisions[$facts['C08']['id']]['selected'])->toBeFalse()
                ->and($decisions[$facts['C09']['id']]['selected'])->toBe($article['id'] === 'S05');
            $contrasts[] = ['article' => $article['id'], 'result_method_limits_retained' => true,
                'auxiliary_fields_excluded_with_reason' => true];
        }
        $opposition = array_values(array_filter($p2['findings'], fn ($finding) => $finding['proposal']['type'] === 'contradiction'))[0];
        $findingDecisions = array_column($result['selection_snapshot']['finding_decisions'], null, 'finding_ref');
        expect($findingDecisions[$opposition['id']])->toMatchArray(['selected' => false, 'reason_code' => 'unresolved'])
            ->and($result['protected_finding_refs'])->toContain($opposition['id'])
            ->and($opposition['relation_confirmed'])->toBeFalse();
        foreach ($p2['findings'] as $finding) {
            if ($finding['proposal']['comparison']['status'] !== 'comparable') {
                expect($result['protected_finding_refs'])->toContain($finding['id']);
            }
        }
        $path = storage_path('app/private/p3-selection');
        if (! is_dir($path)) {
            mkdir($path, 0700, true);
        }
        file_put_contents($path.'/approved-corpus-results.json', json_encode([
            'corpus_id' => $reference['corpus_id'], 'reference_sha256' => hash_file('sha256', $directory.'/referencia_corpus.json'),
            'contrast' => $contrasts, 'result' => $result], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }
});

test('P3 refuses invalid P2 input instead of hiding the failed comparison', function () {
    [$run] = EvidenceRetrievalFixtures::ready(P1Fixtures::samples());
    P3Fixtures::fake($run, fn () => throw new LogicException('P3 must not be called'),
        fn () => Http::response(EvidenceRetrievalFixtures::response([], '{broken')));
    $result = (new SimulatedP3Selection)->handle($run->project->user, $run, 'gemini-4-hydrogen');
    expect($result['error'])->toBe('invalid_p2_input')->and($result['frozen'])->toBeFalse()
        ->and($result['request'])->toBeNull()->and($result['p2_result']['response_body'])->not->toBeNull();
    Http::assertSentCount(11);
});

test('P3 checks ownership and model binding and returned copies cannot change retained inputs', function () {
    [$run] = EvidenceRetrievalFixtures::ready(P1Fixtures::samples());
    P3Fixtures::fake($run);
    $service = new SimulatedP3Selection;
    expect(fn () => $service->handle(User::factory()->create(), $run, 'gemini-4-hydrogen'))->toThrow(AuthorizationException::class);
    Http::assertNothingSent();
    $p2 = $service->prepare($run->project->user, $run, 'gemini-4-hydrogen');
    $p2['findings'] = [];
    expect($service->prepare($run->project->user, $run, 'gemini-4-hydrogen')['findings'])->not->toBeEmpty();
    expect(fn () => $service->handle($run->project->user, $run, 'other-model'))->toThrow(LogicException::class);
    Http::assertSentCount(11);
});

test('P3 invalidates publication after cleanup and revalidates before further calls', function () {
    [$run, $preparation] = EvidenceRetrievalFixtures::ready(P1Fixtures::samples());
    P3Fixtures::fake($run, function ($plan) use ($preparation) {
        $preparation->forceFill(['cleanup_status' => 'pending'])->save();

        return Http::response(P3Fixtures::envelope($plan));
    });
    $service = new SimulatedP3Selection;
    expect(fn () => $service->handle($run->project->user, $run, 'gemini-4-hydrogen'))->toThrow(LogicException::class);
    Http::assertSentCount(12);
    expect(fn () => $service->handle($run->project->user, $run, 'gemini-4-hydrogen'))->toThrow(LogicException::class);
    Http::assertSentCount(12);
});

test('P3 revalidates frozen results when the current policy denies access', function () {
    [$run] = EvidenceRetrievalFixtures::ready(P1Fixtures::samples());
    P3Fixtures::fake($run);
    $owner = $run->project->user;
    $service = new SimulatedP3Selection;
    $service->handle($owner, $run, 'gemini-4-hydrogen');
    Gate::before(fn ($user, $ability) => $ability === 'view' ? false : null);
    expect(fn () => $service->handle($owner, $run, 'gemini-4-hydrogen'))->toThrow(AuthorizationException::class);
    Http::assertSentCount(12);
});

test('P3 refuses production, open transports and allowed stray URL exceptions', function () {
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake();
    config(['file_search.allow_real' => false, 'gemini.allow_real' => false]);
    $service = new SimulatedP3Selection;
    foreach (['file_search.allow_real', 'gemini.allow_real'] as $key) {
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

test('P3 retains invalid responses and uncertain outcomes without retry or partially frozen plans', function () {
    [$run] = EvidenceRetrievalFixtures::ready(P1Fixtures::samples());
    P3Fixtures::fake($run);
    $prepared = new SimulatedP3Selection;
    $prepared->prepare($run->project->user, $run, 'gemini-4-hydrogen');
    $cases = [
        'invalid_response_envelope' => fn ($plan) => Http::response(array_replace(P3Fixtures::envelope($plan), ['model' => 'other-model'])),
        'response_not_completed' => fn ($plan) => Http::response(array_replace(P3Fixtures::envelope($plan), ['status' => 'incomplete'])),
        'invalid_response_steps' => fn ($plan) => Http::response(array_replace(P3Fixtures::envelope($plan), ['tools' => [['type' => 'file_search']]])),
        'invalid_response_content' => function ($plan) {
            $body = P3Fixtures::envelope($plan);
            $body['steps'][0]['content'][0]['annotations'] = [['type' => 'file_citation']];

            return Http::response($body);
        },
        'invalid_json' => fn () => Http::response(EvidenceRetrievalFixtures::response([], '{broken')),
        'response_size_limit' => fn () => Http::response(str_repeat('x', 2 * 1024 * 1024 + 1)),
        'http_failure' => fn () => Http::response(['error' => 'synthetic'], 503),
        'transport_outcome_unknown' => fn () => Http::failedConnection(),
        'selective_result_omission' => function ($plan, $input) {
            $resultRefs = [];
            foreach ($input['documents'] as $document) {
                foreach ($document['facts'] as $fact) {
                    if ($fact['field_code'] === 'C06') {
                        $resultRefs[] = $fact['id'];
                    }
                }
            }
            foreach ($plan['fact_decisions'] as &$decision) {
                if (in_array($decision['fact_ref'], $resultRefs, true)) {
                    $decision['selected'] = false;
                    $decision['reason_code'] = 'out_of_scope';
                    $decision['reason'] = 'Se propone usar únicamente los hallazgos positivos, sin sus resultados opuestos.';
                }
            }
            unset($decision);

            return Http::response(P3Fixtures::envelope($plan));
        },

        'incomplete_or_foreign_decisions' => function ($plan) {
            array_pop($plan['fact_decisions']);

            return Http::response(P3Fixtures::envelope($plan));
        },
    ];
    foreach ($cases as $error => $response) {
        // Independent simulation branch of internally prepared inputs, not an external import.
        $service = clone $prepared;
        P3Fixtures::fake($run, $response);
        $result = $service->handle($run->project->user, $run, 'gemini-4-hydrogen');
        expect($result['error'])->toBe($error)->and($result['ready_for_p4'])->toBeFalse()
            ->and($result['frozen'])->toBeFalse()->and($result['selection_snapshot'])->toBeNull();
        expect($service->handle($run->project->user, $run, 'gemini-4-hydrogen'))->toBe($result);
        Http::assertSentCount(1);
    }
});
