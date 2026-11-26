<?php

use App\Exceptions\DocumentOperationFailed;
use App\Models\AnalysisRun;
use App\Models\User;
use App\Services\Writing\P4Prompt;
use App\Services\Writing\SimulatedP4Writing;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\EvidenceRetrievalFixtures;
use Tests\Support\P1Fixtures;
use Tests\Support\P3Fixtures;
use Tests\Support\P4Fixtures;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(DatabaseMigrations::class);

afterEach(fn () => Date::setTestNow(null));

test('P4 drafts integrated synthesis from frozen P3 and retains exact final blocks for future P5 P6', function () {
    [$run, $preparation] = EvidenceRetrievalFixtures::ready(P1Fixtures::samples());
    $runBefore = $run->getAttributes();
    $preparationBefore = $preparation->getAttributes();
    P4Fixtures::fake($run);
    $service = new SimulatedP4Writing;
    $p3 = $service->prepare($run->project->user, $run, 'gemini-4-hydrogen');
    $inputHash = hash('sha256', json_encode($p3, JSON_THROW_ON_ERROR));
    Http::assertSentCount(12);
    $result = $service->handle($run->project->user, $run, 'gemini-4-hydrogen');
    expect($result)->toMatchArray(['stage' => 'P4', 'simulation_only' => true, 'technical_valid' => true,
        'semantic_review' => 'required', 'scientific_verification' => 'not_performed', 'scientifically_approved' => false])
        ->and($result['p3_result'])->toBe($p3)->and($result['p1_p2_p3_inputs_sha256'])->toBe($inputHash)
        ->and($run->fresh()->getAttributes())->toBe($runBefore)
        ->and($preparation->fresh()->getAttributes())->toBe($preparationBefore)
        ->and(config('gemini.allow_real'))->toBeFalse()->and(config('file_search.allow_real'))->toBeFalse()
        ->and($result['blocks_sha256'])->toBe(hash('sha256', json_encode($result['writing_blocks'], JSON_THROW_ON_ERROR)));
    foreach ($result['writing_blocks'] as $index => $block) {
        expect($block['id'])->toHaveLength(64)->and($block['position'])->toBe($index + 1)
            ->and($block['run_id'])->toBe($run->id)
            ->and($block['content_sha256'])->toBe(hash('sha256', $block['content']));
    }
    $copy = $result;
    $copy['writing_blocks'][0]['content'] = 'Reescritura externa';
    expect($service->handle($run->project->user, $run, 'gemini-4-hydrogen'))->toBe($result);
    Http::assertSentCount(13);
    Http::assertSent(function ($request) {
        if (($request['system_instruction'] ?? null) !== P4Prompt::INSTRUCTION) {
            return false;
        }
        $input = json_decode($request['input'], true, 64, JSON_THROW_ON_ERROR);
        expect($request['store'])->toBeFalse()->and($request['background'])->toBeFalse()
            ->and(isset($request['tools']))->toBeFalse()->and($request->hasHeader('x-goog-api-key'))->toBeFalse();
        foreach (['expected_fields', 'comparative_reference', 'expected_findings', 'source_pages', 'response_body'] as $forbidden) {
            expect(str_contains($request['input'], $forbidden))->toBeFalse();
        }
        expect(array_column($input['facts'], 'field_code'))->not->toContain('C01', 'C08');

        return true;
    });

    if ($directory = getenv('EVIDENCE_CORPUS_PATH')) {
        // Expected results are independent, read only after all model calls.
        $reference = json_decode(file_get_contents($directory.'/referencia_corpus.json'), true, 64, JSON_THROW_ON_ERROR);
        $text = implode("\n\n", array_column($result['writing_blocks'], 'content'));
        expect($text)->toContain('8 puntos [D1]', '7 puntos [D2]', 'reducción de 3 puntos [D3]',
            'sin tratarlos como réplicas idénticas', 'sin medidas de dispersión',
            'Como agenda explícita [D5]', 'brecha inferida', 'no constituye evidencia de resultados futuros')
            ->and($reference['documents'][0]['expected_effect_points'])->toBe(8)
            ->and($reference['documents'][1]['expected_effect_points'])->toBe(7)
            ->and($reference['documents'][2]['expected_effect_points'])->toBe(-3);
        $p2 = $p3['p2_result'];
        $opposition = array_values(array_filter($p2['findings'], fn ($finding) => $finding['proposal']['type'] === 'contradiction'))[0];
        $decisions = array_column($p3['selection_snapshot']['finding_decisions'], null, 'finding_ref');
        expect($decisions[$opposition['id']]['selected'])->toBeFalse()
            ->and($result['writing_blocks'][0]['context_refs'])->toContain($opposition['id'])
            ->and($result['writing_blocks'][0]['related_finding_refs'])->not->toContain($opposition['id'])
            ->and($result['writing_blocks'][0]['related_document_refs'])->toHaveCount(5);
        $origins = array_column($result['writing_blocks'][2]['gap_origins'], 'origin', 'finding_ref');
        foreach ($p2['findings'] as $finding) {
            if ($finding['proposal']['type'] === 'research_gap') {
                expect($origins[$finding['id']])->toBe($finding['proposal']['gap_origin']);
            }
        }
        $path = storage_path('app/private/p4-writing');
        if (! is_dir($path)) {
            mkdir($path, 0700, true);
        }
        file_put_contents($path.'/approved-corpus-results.json', json_encode([
            'corpus_id' => $reference['corpus_id'], 'reference_sha256' => hash_file('sha256', $directory.'/referencia_corpus.json'),
            'contrast' => ['convergence_and_opposing_result' => true, 'different_conditions' => true,
                'limits_and_uncertainty' => true, 'declared_vs_inferred' => true],
            'result' => $result], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        file_put_contents($path.'/approved-corpus-draft.txt', $text);
    }
});

test('P4 does not call writing when frozen P3 has insufficient evidence', function () {
    [$run] = EvidenceRetrievalFixtures::ready(P1Fixtures::samples());
    P4Fixtures::fake($run, fn () => throw new LogicException('P4 must not be called'), function ($plan) {
        foreach ($plan['fact_decisions'] as &$decision) {
            $decision['selected'] = false;
            $decision['reason_code'] = 'insufficient';
        }
        unset($decision);
        foreach ($plan['finding_decisions'] as &$decision) {
            $decision['selected'] = false;
            $decision['reason_code'] = 'unresolved';
        }
        unset($decision);
        $plan['axes'] = [];

        return Http::response(P3Fixtures::envelope($plan));
    });
    $result = (new SimulatedP4Writing)->handle($run->project->user, $run, 'gemini-4-hydrogen');
    expect($result['error'])->toBe('p3_not_ready')->and($result['request'])->toBeNull()
        ->and($result['writing_blocks'])->toBe([])->and($result['p3_result']['frozen'])->toBeTrue()
        ->and($result['p3_result']['ready_for_p4'])->toBeFalse();
    Http::assertSentCount(12);
});

test('P4 checks owner and binding before HTTP and revalidates cached drafts through the current policy', function () {
    [$run] = EvidenceRetrievalFixtures::ready(P1Fixtures::samples());
    P4Fixtures::fake($run);
    $service = new SimulatedP4Writing;
    $owner = $run->project->user;
    expect(fn () => $service->handle(User::factory()->create(), $run, 'gemini-4-hydrogen'))->toThrow(AuthorizationException::class);
    Http::assertNothingSent();
    $p3 = $service->prepare($owner, $run, 'gemini-4-hydrogen');
    $p3['selection_snapshot']['axes'] = [];
    expect($service->prepare($owner, $run, 'gemini-4-hydrogen')['selection_snapshot']['axes'])->not->toBeEmpty();
    expect(fn () => $service->handle($owner, $run, 'another-model'))->toThrow(LogicException::class);
    $service->handle($owner, $run, 'gemini-4-hydrogen');
    Gate::before(fn ($user, $ability) => $ability === 'view' ? false : null);
    expect(fn () => $service->handle($owner, $run, 'gemini-4-hydrogen'))->toThrow(AuthorizationException::class);
    Http::assertSentCount(13);
});

test('P4 refuses to publish after cleanup without reversing its durable state', function () {
    [$run, $preparation] = EvidenceRetrievalFixtures::ready(P1Fixtures::samples());
    P4Fixtures::fake($run, function ($blocks) use ($preparation) {
        $preparation->forceFill(['cleanup_status' => 'pending'])->save();

        return Http::response(P4Fixtures::envelope($blocks));
    });
    $service = new SimulatedP4Writing;
    expect(fn () => $service->handle($run->project->user, $run, 'gemini-4-hydrogen'))->toThrow(LogicException::class);
    Http::assertSentCount(13);
    expect(fn () => $service->handle($run->project->user, $run, 'gemini-4-hydrogen'))->toThrow(LogicException::class);
    Http::assertSentCount(13);
});

test('P4 detects original changes before returning retained blocks', function () {
    [$run] = EvidenceRetrievalFixtures::ready(P1Fixtures::samples());
    P4Fixtures::fake($run);
    $service = new SimulatedP4Writing;
    $service->handle($run->project->user, $run, 'gemini-4-hydrogen');
    $path = $run->runDocuments()->firstOrFail()->document->private_path;
    Storage::disk('documents')->put($path, Storage::disk('documents')->get($path).'changed');
    expect(fn () => $service->handle($run->project->user, $run, 'gemini-4-hydrogen'))->toThrow(DocumentOperationFailed::class);
    Http::assertSentCount(13);
});

test('P4 refuses production, open real flags and stray URL exemptions', function () {
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake();
    config(['file_search.allow_real' => false, 'gemini.allow_real' => false]);
    $service = new SimulatedP4Writing;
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

test('P4 preserves malformed and uncertain responses without retries or partial blocks', function () {
    [$run] = EvidenceRetrievalFixtures::ready(P1Fixtures::samples());
    P4Fixtures::fake($run);
    $prepared = new SimulatedP4Writing;
    $prepared->prepare($run->project->user, $run, 'gemini-4-hydrogen');
    $cases = [
        'invalid_response_envelope' => fn ($blocks) => Http::response(array_replace(P4Fixtures::envelope($blocks), ['model' => 'other-model'])),
        'response_not_completed' => fn ($blocks) => Http::response(array_replace(P4Fixtures::envelope($blocks), ['status' => 'incomplete'])),
        'invalid_response_steps' => fn ($blocks) => Http::response(array_replace(P4Fixtures::envelope($blocks), ['tools' => [['type' => 'file_search']]])),
        'invalid_response_content' => function ($blocks) {
            $body = P4Fixtures::envelope($blocks);
            $body['steps'][0]['content'][0]['annotations'] = [['type' => 'file_citation']];

            return Http::response($body);
        },
        'invalid_json' => fn () => Http::response(EvidenceRetrievalFixtures::response([], '{broken')),
        'response_size_limit' => fn () => Http::response(str_repeat('x', 2 * 1024 * 1024 + 1)),
        'http_failure' => fn () => Http::response(['error' => 'synthetic'], 503),
        'transport_outcome_unknown' => fn () => Http::failedConnection(),
        'excluded_or_foreign_source' => function ($blocks) {
            $blocks[0]['source_fact_refs'][] = 'foreign';

            return Http::response(P4Fixtures::envelope($blocks));
        },
    ];
    foreach ($cases as $error => $response) {
        $service = clone $prepared;
        P4Fixtures::fake($run, $response);
        $result = $service->handle($run->project->user, $run, 'gemini-4-hydrogen');
        expect($result['error'])->toBe($error)->and($result['writing_blocks'])->toBe([])
            ->and($result['scientifically_approved'])->toBeFalse()
            ->and($service->handle($run->project->user, $run, 'gemini-4-hydrogen'))->toBe($result);
        Http::assertSentCount(1);
    }
});
