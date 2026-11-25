<?php

use App\Exceptions\DocumentOperationFailed;
use App\Models\AnalysisRun;
use App\Models\User;
use App\Services\Evidence\PdfFragmentComparison;
use App\Services\Evidence\SimulatedEvidenceRetrieval;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\EvidenceRetrievalFixtures;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(DatabaseMigrations::class);

afterEach(fn () => Date::setTestNow(null));

function retrievalFake(array $response): void
{
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake(['https://generativelanguage.googleapis.com/v1/interactions' => Http::response($response)]);
}

test('prepared run retrieves fragments from five original PDFs without starting P1', function () {
    [$run, $preparation, $samples] = EvidenceRetrievalFixtures::ready();
    $annotations = [];
    $originals = [];
    $anchorComparisons = [];
    foreach ($run->runDocuments as $selected) {
        $name = pathinfo($selected->original_name_snapshot, PATHINFO_FILENAME);
        $sample = $samples[$name];
        $annotations[] = ['type' => 'file_citation', 'file_name' => $selected->fileSearch->remote_document_name,
            'document_uri' => $preparation->remote_store_name, 'source' => $sample['fragment'], 'page_number' => $sample['page']];
        foreach ($sample['anchors'] as $anchor) {
            $comparison = (new PdfFragmentComparison)->compare($sample['bytes'], $selected->sha256_snapshot, $anchor['text'], $anchor['page']);
            expect($comparison['status'])->toBe('page_matches');
            $anchorComparisons[] = ['document_id' => $selected->document_id, 'physical_page' => $anchor['page'], 'comparison' => $comparison];
        }
        $originals[] = ['run_document_id' => $selected->id, 'document_id' => $selected->document_id, 'sha256' => $selected->sha256_snapshot];
    }
    $response = EvidenceRetrievalFixtures::response($annotations);
    retrievalFake($response);
    $before = $run->fresh()->getAttributes();
    $readyBefore = $preparation->fresh()->getAttributes();
    $result = app(SimulatedEvidenceRetrieval::class)->handle($run->project->user, $run, 'Recupera los resultados principales declarados en los documentos.', 'gemini-4-hydrogen');
    expect($result['simulation_only'])->toBeTrue()->and($result['candidate_count'])->toBe(5)
        ->and($result['raw_response'])->toBe($response)
        ->and($result['scientific_verification'])->toBe('not_performed')
        ->and($run->fresh()->getAttributes())->toBe($before)
        ->and($preparation->fresh()->getAttributes())->toBe($readyBefore);
    foreach ($result['items'] as $index => $item) {
        expect($item)->toMatchArray($originals[$index])->and($item['status'])->toBe('attributable');
    }
    Http::assertSentCount(1);
    Http::assertSent(fn ($request) => $request->method() === 'POST'
        && $request['tools'] === [['type' => 'file_search', 'file_search_store_names' => [$preparation->remote_store_name], 'top_k' => 5]]
        && $request['store'] === false && $request['background'] === false && ! $request->hasHeader('x-goog-api-key'));
    if (getenv('EVIDENCE_CORPUS_PATH')) {
        $directory = storage_path('app/private/evidence-retrieval');
        if (! is_dir($directory)) {
            mkdir($directory, 0700, true);
        }
        file_put_contents($directory.'/approved-corpus-observation.json', json_encode(['corpus_id' => 'feedback-intro-v1-20261125',
            'reference_sha256' => '1c8be3df752b9d0e56a5c674b7b22b8d5e5f50023391c0513774078c8d1aa0c9',
            'originals' => $originals, 'anchor_comparisons' => $anchorComparisons, 'observation' => $result], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }
});

test('retrieval enforces owner, readiness and original snapshot before HTTP', function () {
    [$run, $preparation] = EvidenceRetrievalFixtures::ready();
    retrievalFake(EvidenceRetrievalFixtures::response([]));
    $service = app(SimulatedEvidenceRetrieval::class);
    $owner = $run->project->user;
    expect(fn () => $service->handle(User::factory()->create(), $run, 'Evidence?', 'gemini-4-hydrogen'))->toThrow(AuthorizationException::class);
    $preparation->forceFill(['cleanup_status' => 'pending'])->save();
    expect(fn () => $service->handle($owner, $run, 'Evidence?', 'gemini-4-hydrogen'))->toThrow(LogicException::class);
    Http::assertNothingSent();
});

test('retrieval refuses a changed original and input changes during HTTP', function () {
    [$run, $preparation] = EvidenceRetrievalFixtures::ready();
    retrievalFake(EvidenceRetrievalFixtures::response([]));
    $selected = $run->runDocuments()->firstOrFail();
    $path = $selected->document->private_path;
    $bytes = Storage::disk('documents')->get($path);
    Storage::disk('documents')->put($path, $bytes.'changed');
    $service = app(SimulatedEvidenceRetrieval::class);
    expect(fn () => $service->handle($run->project->user, $run, 'Evidence?', 'gemini-4-hydrogen'))->toThrow(DocumentOperationFailed::class);
    Http::assertNothingSent();
    Storage::disk('documents')->put($path, $bytes);
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake(function () use ($preparation) {
        $preparation->forceFill(['cleanup_status' => 'pending'])->save();

        return Http::response(EvidenceRetrievalFixtures::response([]));
    });
    expect(fn () => $service->handle($run->project->user, $run, 'Evidence?', 'gemini-4-hydrogen'))->toThrow(LogicException::class);
});

test('simulation never bypasses real transport locks or stray request prevention', function () {
    [$run] = EvidenceRetrievalFixtures::ready();
    $service = app(SimulatedEvidenceRetrieval::class);
    retrievalFake(EvidenceRetrievalFixtures::response([]));
    foreach (['file_search.allow_real', 'gemini.allow_real'] as $key) {
        config([$key => true]);
        expect(fn () => $service->handle($run->project->user, $run, 'Evidence?', 'gemini-4-hydrogen'))->toThrow(LogicException::class);
        config([$key => false]);
    }
    Http::allowStrayRequests(['https://generativelanguage.googleapis.com/*']);
    expect(fn () => $service->handle($run->project->user, $run, 'Evidence?', 'gemini-4-hydrogen'))->toThrow(LogicException::class);
    Http::assertNothingSent();
    Http::preventStrayRequests(false);
    expect(fn () => $service->handle($run->project->user, $run, 'Evidence?', 'gemini-4-hydrogen'))->toThrow(LogicException::class);
    Http::assertNothingSent();
});

test('HTTP retrieval distinguishes absence, incomplete output and non-attributable sources', function () {
    [$run, , $samples] = EvidenceRetrievalFixtures::ready();
    $service = app(SimulatedEvidenceRetrieval::class);
    $selected = $run->runDocuments()->firstOrFail();
    $base = ['type' => 'file_citation', 'file_name' => $selected->fileSearch->remote_document_name];
    $sample = $samples[pathinfo($selected->original_name_snapshot, PATHINFO_FILENAME)];
    foreach ([
        [EvidenceRetrievalFixtures::response([], 'NOT_FOUND'), 'insufficient'],
        [array_replace(EvidenceRetrievalFixtures::response([]), ['status' => 'incomplete']), 'insufficient'],
        [EvidenceRetrievalFixtures::response([array_replace($base, ['source' => 'Invented outcome 123456789.'])]), 'unverifiable'],
        [EvidenceRetrievalFixtures::response([array_replace($base, ['file_name' => 'fileSearchStores/foreign/documents/unknown', 'source' => 'Invented'])]), 'unverifiable'],
        [EvidenceRetrievalFixtures::response([$base]), 'insufficient'],
        [EvidenceRetrievalFixtures::response([array_replace($base, ['source' => $sample['fragment'], 'page_number' => 99])]), 'unverifiable'],
    ] as [$response, $status]) {
        retrievalFake($response);
        $result = $service->handle($run->project->user, $run, 'Evidence?', 'gemini-4-hydrogen');
        expect($result['status'])->toBe($status)->and($result['candidate_count'])->toBe(0);
    }
});

test('retrieval transport is unavailable outside testing even with an HTTP fake', function () {
    Http::fake();
    config(['file_search.allow_real' => false, 'gemini.allow_real' => false]);
    app()->detectEnvironment(fn () => 'production');
    try {
        expect(fn () => app(SimulatedEvidenceRetrieval::class)->handle(new User, new AnalysisRun, 'Evidence?', 'gemini-4-hydrogen'))
            ->toThrow(LogicException::class);
        Http::assertNothingSent();
    } finally {
        app()->detectEnvironment(fn () => 'testing');
    }
});
