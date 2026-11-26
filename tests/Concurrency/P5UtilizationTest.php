<?php

use App\Exceptions\DocumentOperationFailed;
use App\Models\AnalysisRun;
use App\Models\User;
use App\Services\Utilization\P5Prompt;
use App\Services\Utilization\SimulatedP5Utilization;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\EvidenceRetrievalFixtures;
use Tests\Support\P1Fixtures;
use Tests\Support\P4Fixtures;
use Tests\Support\P5Fixtures;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(DatabaseMigrations::class);
afterEach(fn () => Date::setTestNow(null));

test('P5 annotates frozen P4 with reusable matches and preserves all upstream bytes', function () {
    [$run, $preparation] = EvidenceRetrievalFixtures::ready(P1Fixtures::samples());
    $runBefore = $run->getAttributes();
    $preparationBefore = $preparation->getAttributes();
    P5Fixtures::fake($run);
    $service = new SimulatedP5Utilization;
    $owner = $run->project->user;
    $p4 = $service->prepare($owner, $run, 'gemini-4-hydrogen');
    Http::assertSentCount(13);
    $result = $service->handle($owner, $run, 'gemini-4-hydrogen');
    expect($result)->toMatchArray(['stage' => 'P5', 'simulation_only' => true, 'technical_valid' => true,
        'semantic_review' => 'required', 'scientific_verification' => 'not_performed', 'scientifically_approved' => false])
        ->and($result['p4_result'])->toBe($p4)
        ->and($result['p1_p2_p3_p4_inputs_sha256'])->toBe(hash('sha256', json_encode($p4, JSON_THROW_ON_ERROR)))
        ->and($result['blocks_sha256'])->toBe($p4['blocks_sha256'])
        ->and($result['matches_sha256'])->toBe(hash('sha256', json_encode($result['usage_matches'], JSON_THROW_ON_ERROR)))
        ->and($run->fresh()->getAttributes())->toBe($runBefore)
        ->and($preparation->fresh()->getAttributes())->toBe($preparationBefore);
    $sources = $result['usage_scope']['sources'];
    expect($result['source_usage'])->toHaveCount(count($sources));
    foreach ($result['usage_matches'] as $match) {
        expect($match['id'])->toHaveLength(64)->and($match['run_id'])->toBe($run->id);
        if ($match['usage_status'] === 'used') {
            $block = array_column($p4['writing_blocks'], null, 'id')[$match['block_ref']];
            expect($block['content'])->toContain($match['matched_text']);
        }
    }
    $copy = $p4;
    $copy['writing_blocks'][0]['content'] = 'mutación externa';
    expect($service->prepare($owner, $run, 'gemini-4-hydrogen'))->toBe($p4)
        ->and($service->handle($owner, $run, 'gemini-4-hydrogen'))->toBe($result);
    Http::assertSentCount(14);
    Http::assertSent(function ($request) use ($p4) {
        if (($request['system_instruction'] ?? null) !== P5Prompt::INSTRUCTION) {
            return false;
        }
        $input = json_decode($request['input'], true, 64, JSON_THROW_ON_ERROR);
        expect($input['writing_blocks'])->toBe($p4['writing_blocks'])
            ->and($input['selection_sha256'])->toBe($p4['p3_result']['selection_sha256'])
            ->and($request['store'])->toBeFalse()->and($request['background'])->toBeFalse()
            ->and(isset($request['tools']))->toBeFalse()->and($request->hasHeader('x-goog-api-key'))->toBeFalse();
        foreach (['expected_fields', 'expected_findings', 'comparative_reference', 'response_body', 'source_pages'] as $forbidden) {
            expect(str_contains($request['input'], $forbidden))->toBeFalse();
        }

        return true;
    });
    if ($directory = getenv('EVIDENCE_CORPUS_PATH')) {
        // Independent oracle read only after all requests; never supplied to the stand-in.
        $reference = json_decode(file_get_contents($directory.'/referencia_corpus.json'), true, 64, JSON_THROW_ON_ERROR);
        expect($reference['documents'][0]['expected_effect_points'])->toBe(8)
            ->and($reference['documents'][1]['expected_effect_points'])->toBe(7)
            ->and($reference['documents'][2]['expected_effect_points'])->toBe(-3);
        $documents = $p4['p3_result']['p2_result']['p1_results'];
        foreach ([0 => '8 puntos [D1]', 1 => '7 puntos [D2]', 2 => 'reducción de 3 puntos [D3]'] as $index => $quote) {
            $fact = array_values(array_filter($documents[$index]['facts'], fn ($fact) => $fact['field_code'] === 'C06'))[0];
            $match = array_values(array_filter($result['usage_matches'], fn ($row) => $row['source_ref'] === $fact['id']))[0];
            expect($match)->toMatchArray(['usage_status' => 'used', 'matched_text' => $quote, 'selected' => true]);
        }
        $method = array_values(array_filter($documents[0]['facts'], fn ($fact) => $fact['field_code'] === 'C03'))[0];
        $match = array_values(array_filter($result['usage_matches'], fn ($row) => $row['source_ref'] === $method['id']))[0];
        expect($match['usage_status'])->toBe('ambiguous');
        $opposition = array_values(array_filter($result['source_usage'], fn ($row) => $row['source_type'] === 'finding' && $row['protected'] && ! $row['selected']));
        expect($opposition)->not->toBeEmpty()->and(array_column($opposition, 'usage_status'))->toContain('ambiguous');
        $path = storage_path('app/private/p5-utilization');
        if (! is_dir($path)) {
            mkdir($path, 0700, true);
        }
        file_put_contents($path.'/approved-corpus-results.json', json_encode(['corpus_id' => $reference['corpus_id'],
            'reference_sha256' => hash_file('sha256', $directory.'/referencia_corpus.json'),
            'independent_contrast' => ['three_effect_passages' => true, 'method_unresolved' => true, 'opposition_not_promoted' => true],
            'result' => $result], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }
});

test('P5 stops before correspondence HTTP for invalid P4', function () {
    [$run] = EvidenceRetrievalFixtures::ready(P1Fixtures::samples());
    P5Fixtures::fake($run, fn () => Http::response(P4Fixtures::envelope([])), changeP5: fn () => throw new LogicException('Unexpected P5'));
    $result = (new SimulatedP5Utilization)->handle($run->project->user, $run, 'gemini-4-hydrogen');
    expect($result['error'])->toBe('p4_not_ready')->and($result['request'])->toBeNull()->and($result['usage_matches'])->toBe([]);
    Http::assertSentCount(13);
});

test('P5 revalidates owner session and cached annotations', function () {
    [$run] = EvidenceRetrievalFixtures::ready(P1Fixtures::samples());
    P5Fixtures::fake($run);
    $service = new SimulatedP5Utilization;
    $owner = $run->project->user;
    expect(fn () => $service->handle(User::factory()->create(), $run, 'gemini-4-hydrogen'))->toThrow(AuthorizationException::class);
    Http::assertNothingSent();
    $service->handle($owner, $run, 'gemini-4-hydrogen');
    expect(fn () => $service->handle($owner, $run, 'another-model'))->toThrow(LogicException::class);
    Gate::before(fn ($user, $ability) => $ability === 'view' ? false : null);
    expect(fn () => $service->handle($owner, $run, 'gemini-4-hydrogen'))->toThrow(AuthorizationException::class);
    Http::assertSentCount(14);
});

test('P5 rejects changed originals when returning cached annotations', function () {
    [$run] = EvidenceRetrievalFixtures::ready(P1Fixtures::samples());
    P5Fixtures::fake($run);
    $service = new SimulatedP5Utilization;
    $service->handle($run->project->user, $run, 'gemini-4-hydrogen');
    $path = $run->runDocuments()->firstOrFail()->document->private_path;
    Storage::disk('documents')->put($path, Storage::disk('documents')->get($path).'changed');
    expect(fn () => $service->handle($run->project->user, $run, 'gemini-4-hydrogen'))->toThrow(DocumentOperationFailed::class);
    Http::assertSentCount(14);
});

test('P5 cannot return annotations after cleanup begins during correspondence HTTP', function () {
    [$run, $preparation] = EvidenceRetrievalFixtures::ready(P1Fixtures::samples());
    P5Fixtures::fake($run, changeP5: function ($rows) use ($preparation) {
        $preparation->forceFill(['cleanup_status' => 'pending'])->save();

        return Http::response(P4Fixtures::envelope($rows));
    });
    $service = new SimulatedP5Utilization;
    expect(fn () => $service->handle($run->project->user, $run, 'gemini-4-hydrogen'))->toThrow(LogicException::class);
    expect(fn () => $service->handle($run->project->user, $run, 'gemini-4-hydrogen'))->toThrow(LogicException::class);
    Http::assertSentCount(14);
});

test('P5 remains fake only under closed real flags testing and no URL exemptions', function () {
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake();
    config(['file_search.allow_real' => false, 'gemini.allow_real' => false]);
    $service = new SimulatedP5Utilization;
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

test('P5 retains failed uncertain and invalid responses without retries or partial annotations', function () {
    [$run] = EvidenceRetrievalFixtures::ready(P1Fixtures::samples());
    P5Fixtures::fake($run);
    $prepared = new SimulatedP5Utilization;
    $prepared->prepare($run->project->user, $run, 'gemini-4-hydrogen');
    $cases = [
        'invalid_response_envelope' => fn ($rows) => Http::response(array_replace(P4Fixtures::envelope($rows), ['model' => 'other-model'])),
        'response_not_completed' => fn ($rows) => Http::response(array_replace(P4Fixtures::envelope($rows), ['status' => 'incomplete'])),
        'invalid_response_steps' => fn ($rows) => Http::response(array_replace(P4Fixtures::envelope($rows), ['tools' => [['type' => 'file_search']]])),
        'invalid_response_content' => function ($rows) {
            $body = P4Fixtures::envelope($rows);
            $body['steps'][0]['content'][0]['annotations'] = [['type' => 'file_citation']];

            return Http::response($body);
        },
        'invalid_json' => fn () => Http::response(EvidenceRetrievalFixtures::response([], '{broken')),
        'response_size_limit' => fn () => Http::response(str_repeat('x', 2 * 1024 * 1024 + 1)),
        'http_failure' => fn () => Http::response(['error' => 'synthetic'], 503),
        'transport_outcome_unknown' => fn () => Http::failedConnection(),
        'unknown_or_mistyped_source' => function ($rows) {
            $rows[0]['source_ref'] = 'foreign';

            return Http::response(P4Fixtures::envelope($rows));
        },
        'missing_source_decisions' => fn () => Http::response(P4Fixtures::envelope([])),
    ];
    foreach ($cases as $error => $response) {
        $service = clone $prepared;
        P5Fixtures::fake($run, changeP5: $response);
        $result = $service->handle($run->project->user, $run, 'gemini-4-hydrogen');
        expect($result['error'])->toBe($error)->and($result['usage_matches'])->toBe([])
            ->and($result['scientifically_approved'])->toBeFalse()
            ->and($service->handle($run->project->user, $run, 'gemini-4-hydrogen'))->toBe($result);
        Http::assertSentCount(1);
    }
});
