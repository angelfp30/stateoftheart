<?php

use App\Exceptions\DocumentOperationFailed;
use App\Models\AnalysisRun;
use App\Models\User;
use App\Services\Claims\P6Prompt;
use App\Services\Claims\SimulatedP6Claims;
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
use Tests\Support\P6Fixtures;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(DatabaseMigrations::class);
afterEach(fn () => Date::setTestNow(null));

test('P6 retains frozen P1 P5 and the same P4 blocks with reusable claim evidence links', function () {
    [$run, $preparation] = EvidenceRetrievalFixtures::ready(P1Fixtures::samples());
    $runBefore = $run->getAttributes();
    $preparationBefore = $preparation->getAttributes();
    P6Fixtures::fake($run);
    $service = new SimulatedP6Claims;
    $owner = $run->project->user;
    $p5 = $service->prepare($owner, $run, 'gemini-4-hydrogen');
    Http::assertSentCount(14);
    $result = $service->handle($owner, $run, 'gemini-4-hydrogen');
    $p4 = $p5['p4_result'];
    expect($result)->toMatchArray(['stage' => 'P6', 'simulation_only' => true, 'technical_valid' => true,
        'semantic_review' => 'required', 'scientific_verification' => 'not_performed', 'scientifically_approved' => false])
        ->and($result['p5_result'])->toBe($p5)
        ->and($result['claim_scope']['writing_blocks'])->toBe($p4['writing_blocks'])
        ->and($result['p1_p2_p3_p4_p5_inputs_sha256'])->toBe(hash('sha256', json_encode($p5, JSON_THROW_ON_ERROR)))
        ->and($result['claims_sha256'])->toBe(hash('sha256', json_encode($result['claims'], JSON_THROW_ON_ERROR)))
        ->and($result['blocks_sha256'])->toBe($p4['blocks_sha256'])
        ->and($run->fresh()->getAttributes())->toBe($runBefore)
        ->and($preparation->fresh()->getAttributes())->toBe($preparationBefore);
    foreach ($result['claims'] as $claim) {
        expect($claim['id'])->toHaveLength(64)->and($claim['run_id'])->toBe($run->id)
            ->and($claim['evidence_status_is_proposal'])->toBeTrue();
        $block = array_column($p4['writing_blocks'], null, 'id')[$claim['block_ref']];
        expect($block['content'])->toContain($claim['source_text']);
        foreach ($claim['evidence_links'] as $link) {
            expect($link['fragment_located'])->toBeTrue()->and($link['reference_valid'])->toBeTrue()
                ->and($link['document_ref'])->toBe('document:'.$link['document_id'])
                ->and($link['verified_local_pages'])->toContain($link['page_nullable']);
        }
    }
    expect(array_column($result['coverage'], 'status'))->toContain('uncovered_text')
        ->and(array_column($result['coverage'], 'semantic_coverage'))->each->toBe('not_verified');
    $copy = $p5;
    $copy['p4_result']['writing_blocks'][0]['content'] = 'Mutación externa';
    expect($service->prepare($owner, $run, 'gemini-4-hydrogen'))->toBe($p5)
        ->and($service->handle($owner, $run, 'gemini-4-hydrogen'))->toBe($result);
    Http::assertSentCount(15);
    Http::assertSent(function ($request) use ($p4, $p5) {
        if (($request['system_instruction'] ?? null) !== P6Prompt::INSTRUCTION) {
            return false;
        }
        $input = json_decode($request['input'], true, 64, JSON_THROW_ON_ERROR);
        expect($input['writing_blocks'])->toBe($p4['writing_blocks'])->and($input['p5_usage_matches'])->toBe($p5['usage_matches'])
            ->and($request['store'])->toBeFalse()->and($request['background'])->toBeFalse()
            ->and(isset($request['tools']))->toBeFalse()->and($request->hasHeader('x-goog-api-key'))->toBeFalse();
        foreach (['expected_fields', 'expected_findings', 'comparative_reference', 'response_body', 'source_pages'] as $forbidden) {
            expect(str_contains($request['input'], $forbidden))->toBeFalse();
        }

        return true;
    });
    if ($directory = getenv('EVIDENCE_CORPUS_PATH')) {
        // Independent answers are read after every model request, never passed to the simulator.
        $reference = json_decode(file_get_contents($directory.'/referencia_corpus.json'), true, 64, JSON_THROW_ON_ERROR);
        $sample = [];
        foreach ([0 => ['8 puntos [D1]', 8], 1 => ['7 puntos [D2]', 7], 2 => ['reducción de 3 puntos [D3]', -3]] as $index => [$quote, $effect]) {
            expect($reference['documents'][$index]['expected_effect_points'])->toBe($effect);
            $claim = array_values(array_filter($result['claims'], fn ($row) => $row['source_text'] === $quote))[0];
            $expectedPage = $reference['documents'][$index]['expected_fields']['C06']['page'];
            expect($claim['evidence_status'])->toBe('sufficient')->and($claim['evidence_links'])->not->toBeEmpty();
            foreach ($claim['evidence_links'] as $link) {
                expect($link['document_ref'])->toBe($p4['p3_result']['p2_result']['p1_results'][$index]['document_ref'])
                    ->and($link['page_nullable'])->toBe($expectedPage);
            }
            $sample[] = ['claim' => $claim['claim_text'], 'quote' => $quote, 'article' => $reference['documents'][$index]['id'],
                'page' => $expectedPage, 'proposed_status' => $claim['evidence_status']];
        }
        $path = storage_path('app/private/p6-claims');
        if (! is_dir($path)) {
            mkdir($path, 0700, true);
        }
        file_put_contents($path.'/approved-corpus-results.json', json_encode(['corpus_id' => $reference['corpus_id'],
            'reference_sha256' => hash_file('sha256', $directory.'/referencia_corpus.json'),
            'independent_sample' => $sample, 'result' => $result], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }
});

test('P6 can annotate valid P4 even if the independent P5 proposal failed', function () {
    [$run] = EvidenceRetrievalFixtures::ready(P1Fixtures::samples());
    P6Fixtures::fake($run, changeP5: fn () => Http::response(['error' => 'synthetic'], 503));
    $result = (new SimulatedP6Claims)->handle($run->project->user, $run, 'gemini-4-hydrogen');
    expect($result['technical_valid'])->toBeTrue()->and($result['claims'])->not->toBeEmpty()
        ->and($result['p5_result']['technical_valid'])->toBeFalse()->and($result['claim_scope']['p5_usage_matches'])->toBe([]);
    Http::assertSentCount(15);
});

test('P6 stops before claim HTTP for invalid P4', function () {
    [$run] = EvidenceRetrievalFixtures::ready(P1Fixtures::samples());
    P6Fixtures::fake($run, changeP4: fn () => Http::response(P4Fixtures::envelope([])), changeP6: fn () => throw new LogicException('Unexpected P6'));
    $result = (new SimulatedP6Claims)->handle($run->project->user, $run, 'gemini-4-hydrogen');
    expect($result['error'])->toBe('p4_not_ready')->and($result['request'])->toBeNull()->and($result['claims'])->toBe([]);
    Http::assertSentCount(13);
});

test('P6 checks owner session and current policy before returning retained claims', function () {
    [$run] = EvidenceRetrievalFixtures::ready(P1Fixtures::samples());
    P6Fixtures::fake($run);
    $service = new SimulatedP6Claims;
    $owner = $run->project->user;
    expect(fn () => $service->handle(User::factory()->create(), $run, 'gemini-4-hydrogen'))->toThrow(AuthorizationException::class);
    Http::assertNothingSent();
    $service->handle($owner, $run, 'gemini-4-hydrogen');
    expect(fn () => $service->handle($owner, $run, 'another-model'))->toThrow(LogicException::class);
    Gate::before(fn ($user, $ability) => $ability === 'view' ? false : null);
    expect(fn () => $service->handle($owner, $run, 'gemini-4-hydrogen'))->toThrow(AuthorizationException::class);
    Http::assertSentCount(15);
});

test('P6 detects original changes when returning cached claims', function () {
    [$run] = EvidenceRetrievalFixtures::ready(P1Fixtures::samples());
    P6Fixtures::fake($run);
    $service = new SimulatedP6Claims;
    $service->handle($run->project->user, $run, 'gemini-4-hydrogen');
    $path = $run->runDocuments()->firstOrFail()->document->private_path;
    Storage::disk('documents')->put($path, Storage::disk('documents')->get($path).'changed');
    expect(fn () => $service->handle($run->project->user, $run, 'gemini-4-hydrogen'))->toThrow(DocumentOperationFailed::class);
    Http::assertSentCount(15);
});

test('P6 rechecks cleanup after HTTP and does not reverse durable state', function () {
    [$run, $preparation] = EvidenceRetrievalFixtures::ready(P1Fixtures::samples());
    P6Fixtures::fake($run, changeP6: function ($rows) use ($preparation) {
        $preparation->forceFill(['cleanup_status' => 'pending'])->save();

        return Http::response(P4Fixtures::envelope($rows));
    });
    $service = new SimulatedP6Claims;
    expect(fn () => $service->handle($run->project->user, $run, 'gemini-4-hydrogen'))->toThrow(LogicException::class);
    expect(fn () => $service->handle($run->project->user, $run, 'gemini-4-hydrogen'))->toThrow(LogicException::class);
    Http::assertSentCount(15);
});

test('P6 requires testing closed real flags and HTTP fake without URL exemptions', function () {
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake();
    config(['file_search.allow_real' => false, 'gemini.allow_real' => false]);
    $service = new SimulatedP6Claims;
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

test('P6 preserves invalid and uncertain responses without retries and retains empty coverage for review', function () {
    [$run] = EvidenceRetrievalFixtures::ready(P1Fixtures::samples());
    P6Fixtures::fake($run);
    $prepared = new SimulatedP6Claims;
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
        'unlocatable_source_text' => function ($rows) {
            $rows[0]['source_text'] = 'Inventado';

            return Http::response(P4Fixtures::envelope($rows));
        },
    ];
    foreach ($cases as $error => $response) {
        $service = clone $prepared;
        P6Fixtures::fake($run, changeP6: $response);
        $result = $service->handle($run->project->user, $run, 'gemini-4-hydrogen');
        expect($result['error'])->toBe($error)->and($result['claims'])->toBe([])
            ->and($service->handle($run->project->user, $run, 'gemini-4-hydrogen'))->toBe($result);
        Http::assertSentCount(1);
    }
    $service = clone $prepared;
    P6Fixtures::fake($run, changeP6: fn () => Http::response(P4Fixtures::envelope([])));
    $empty = $service->handle($run->project->user, $run, 'gemini-4-hydrogen');
    expect($empty['claims'])->toBe([])->and(array_column($empty['coverage'], 'status'))->each->toBe('no_claims_proposed');
    Http::assertSentCount(1);
});
