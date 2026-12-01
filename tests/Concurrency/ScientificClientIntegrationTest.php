<?php

use App\Actions\RequestScientificProcessing;
use App\Actions\RevokeScientificProcessing;
use App\Enums\AnalysisRunStatus;
use App\Jobs\AdvanceScientificProcessing;
use App\Models\RunScientificProcessing;
use App\Models\RunStage;
use App\Services\Analysis\ScientificContext;
use App\Services\Analysis\ScientificFailure;
use App\Services\Analysis\ScientificProcessing;
use App\Services\Analysis\ScientificProfile;
use App\Services\Analysis\ScientificReceipt;
use App\Services\Analysis\ScientificResults;
use App\Services\Products\ScientificProductData;
use App\Services\Products\ScientificProducts;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\Support\P1Fixtures;
use Tests\Support\ScientificFixtures;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(DatabaseMigrations::class);

function providerAdmission(int $documents = 5): array
{
    Storage::fake('local', ['throw' => true]);
    Storage::fake('scientific_products', ['throw' => true]);
    // Always reuse portable technical PDFs; never read the approved corpus's private expectations.
    $previousCorpus = getenv('EVIDENCE_CORPUS_PATH');
    putenv('EVIDENCE_CORPUS_PATH');
    try {
        [$run] = ScientificFixtures::ready($documents);
    } finally {
        putenv($previousCorpus === false ? 'EVIDENCE_CORPUS_PATH' : 'EVIDENCE_CORPUS_PATH='.$previousCorpus);
    }
    config(['queue.connections.database.retry_after' => 210]);
    ScientificFixtures::fake($run, providerContract: true, longSignatures: $documents === 7);
    $profile = ScientificProfile::providerSnapshot($documents);
    $processing = app(RequestScientificProcessing::class)->handle($run->project->user, $run, $profile['model'], $profile);

    return [$run, $processing];
}

function providerAdvance($run, int $units = 1): void
{
    for ($i = 0; $i < $units; $i++) {
        $processing = RunScientificProcessing::query()->findOrFail($run->id);
        (new AdvanceScientificProcessing($run->id, $processing->generation))->handle(app(ScientificProcessing::class));
    }
}

test('the actual provider client completes five documents P6 and all products with synthetic HTTP fixtures', function () {
    [$run, $processing] = providerAdmission();
    expect((new AdvanceScientificProcessing($run->id, 1))->timeout)->toBe(150);
    config(['scientific.model' => 'gemini-4-hydrogen', 'scientific.generation.thinking_level' => 'high']);
    providerAdvance($run, 15);
    expect($run->fresh()->status)->toBe(AnalysisRunStatus::Completed);
    $processing->refresh();
    expect($processing->requests_reserved)->toBe(15)->and($processing->output_tokens_reserved)->toBe(124928)
        ->and($processing->persisted_bytes)->toBeLessThan(67108864)
        ->and($processing->persisted_bytes)->toBeGreaterThan(15 * ScientificReceipt::reservation($processing->snapshot));
    $result = app(ScientificResults::class)->get($run->project->user, $run, 'P6');
    expect($result['technical_valid'])->toBeTrue()->and($result['provenance'])->toBe('provider_contract_http_fake')
        ->and($result['simulation_only'])->toBeTrue()->and($result['provider']['returned_model'])->toBe('gemini-3.5-flash-lite')
        ->and($result['provider']['usage']['total_tokens'])->toBe(125);
    $data = app(ScientificProductData::class)->build($run->project->user, $run);
    expect($data['availability'])->toBe('technically_complete')->and($data['simulation_only'])->toBeTrue()
        ->and($data['notice'])->toContain('HTTP fake')->and(json_encode($data['writing']))->not->toContain('SYNTHETIC THOUGHT');
    $products = app(ScientificProducts::class);
    $manifest = $products->generate($run->project->user, $run);
    expect(array_keys($manifest['files']))->toBe(['reports.json', 'reports.html', 'state-of-the-art.docx']);
    foreach (array_keys($manifest['files']) as $name) {
        expect($products->read($run->project->user, $run, $name))->not->toBeEmpty();
    }
    expect($products->generate($run->project->user, $run))->toBe($manifest);
    Http::assertSentCount(15);
    Http::assertSent(fn ($request) => $request['generation_config']['thinking_level'] === 'low'
        && $request['model'] === 'gemini-3.5-flash-lite' && $request['store'] === false && $request['background'] === false);
    expect(Storage::disk('local')->allFiles('private/scientific-receipts'))->toHaveCount(15);
    $directory = storage_path('app/private/scientific-client-validation');
    if (! is_dir($directory)) {
        mkdir($directory, 0700, true);
    }
    file_put_contents($directory.'/five-technical-capacity.json', json_encode([
        'provenance' => 'provider_contract_http_fake', 'documents' => 5,
        'requests_reserved' => $processing->requests_reserved, 'output_tokens_reserved' => $processing->output_tokens_reserved,
        'input_bytes' => $processing->input_bytes, 'persisted_logical_bytes_including_receipt_reservations' => $processing->persisted_bytes,
        'receipt_reservations_bytes' => 15 * ScientificReceipt::reservation($processing->snapshot),
        'authentic_provider_tokens' => null, 'authentic_provider_cost' => null,
    ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
});

test('seven technical documents complete P6 and products within the unchanged persistence budget', function () {
    [$run, $processing] = providerAdmission(7);
    providerAdvance($run, 19);
    $processing->refresh();
    expect($run->fresh()->status)->toBe(AnalysisRunStatus::Completed)
        ->and($processing->requests_reserved)->toBe(19)->and($processing->output_tokens_reserved)->toBe(145408);
    $stages = RunStage::query()->where('run_id', $run->id)->get();
    expect($stages)->toHaveCount(19)->and($stages->every(fn ($stage) => $stage->state === 'completed'))->toBeTrue();
    $bytes = ['snapshot' => strlen(json_encode($processing->snapshot, JSON_THROW_ON_ERROR)),
        'requests' => 0, 'original_responses_base64' => 0, 'results_including_metadata' => 0, 'dependencies' => 0];
    $rawBytes = $receiptLogical = $lateReceipts = 0;
    foreach ($stages as $stage) {
        $bytes['requests'] += strlen($stage->request_body ?? '');
        $bytes['original_responses_base64'] += strlen($stage->response_body ?? '');
        $bytes['results_including_metadata'] += strlen($stage->result_body ?? '');
        $bytes['dependencies'] += strlen(json_encode($stage->dependencies ?? [], JSON_THROW_ON_ERROR));
        $rawBytes += strlen(base64_decode($stage->response_body, true));
        $receipt = app(ScientificReceipt::class)->read($processing, $stage);
        expect($receipt)->not->toBeNull();
        $raw = base64_decode($stage->response_body, true);
        expect($receipt['body_base64'])->toBe($stage->response_body)
            ->and($receipt['response_sha256'])->toBe(hash('sha256', $raw))->toBe($stage->response_sha256)
            ->and($raw)->toContain(ScientificFixtures::opaqueSignature())
            ->and($stage->result_body)->not->toContain(ScientificFixtures::opaqueSignature());
        $receiptLogical += strlen(json_encode($receipt, JSON_THROW_ON_ERROR));
        $lateReceipts += (int) ! $receipt['publication_eligible'];
    }
    $reservation = 19 * ScientificReceipt::reservation($processing->snapshot);
    expect($processing->persisted_bytes)->toBe(array_sum($bytes) + $reservation)
        ->toBeLessThan($processing->snapshot['limits']['persisted_bytes']);
    $files = Storage::disk('local')->allFiles('private/scientific-receipts');
    expect($files)->toHaveCount(19)->and($lateReceipts)->toBe(0);
    $receiptPhysical = array_sum(array_map(fn ($path) => Storage::disk('local')->size($path), $files));
    $result = app(ScientificResults::class)->get($run->project->user, $run, 'P6');
    expect($result['technical_valid'])->toBeTrue()->and($result['provenance'])->toBe('provider_contract_http_fake');
    $products = app(ScientificProducts::class);
    $manifest = $products->generate($run->project->user, $run);
    $productSizes = [];
    foreach (array_keys($manifest['files']) as $name) {
        $body = $products->read($run->project->user, $run, $name);
        expect($body)->not->toBeEmpty();
        $productSizes[$name] = strlen($body);
    }
    Http::assertSentCount(19);
    $directory = storage_path('app/private/scientific-client-validation');
    if (! is_dir($directory)) {
        mkdir($directory, 0700, true);
    }
    file_put_contents($directory.'/seven-technical-capacity.json', json_encode([
        'provenance' => 'provider_contract_http_fake', 'documents' => 7,
        'requests_reserved' => $processing->requests_reserved, 'output_tokens_reserved' => $processing->output_tokens_reserved,
        'input_bytes' => $processing->input_bytes, 'canonical_logical_bytes' => $bytes,
        'canonical_logical_total' => array_sum($bytes), 'original_response_raw_bytes_included_as_base64' => $rawBytes,
        'receipt_reservations_bytes' => $reservation, 'actual_receipts_logical_bytes_not_added_again' => $receiptLogical,
        'actual_receipts_encrypted_file_bytes' => $receiptPhysical, 'late_receipts' => $lateReceipts,
        'persisted_logical_bytes_including_receipt_reservations' => $processing->persisted_bytes,
        'remaining_logical_bytes' => $processing->snapshot['limits']['persisted_bytes'] - $processing->persisted_bytes,
        'product_file_bytes_outside_scientific_ledger' => $productSizes,
        'authentic_provider_tokens' => null, 'authentic_provider_cost' => null,
    ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
});

test('late responses survive revocation lease loss and stale generations without publication or resend', function (string $fault) {
    [$run, $processing] = providerAdmission();
    ScientificFixtures::fake($run, function () use ($run, $fault) {
        if ($fault === 'revocation') {
            app(RevokeScientificProcessing::class)->handle($run->project->user, $run);
        } elseif ($fault === 'generation') {
            DB::table('run_scientific_processing')->where('run_id', $run->id)->increment('generation');
        } else {
            DB::table('run_scientific_processing')->where('run_id', $run->id)->update(['lease_expires_at' => now()->subSecond()->format('Y-m-d H:i:s.uP')]);
        }

        return null;
    }, providerContract: true);
    providerAdvance($run);
    $processing->refresh();
    $stage = RunStage::query()->where('run_id', $run->id)->orderBy('position')->firstOrFail();
    $receipt = app(ScientificReceipt::class)->read($processing, $stage);
    if ($fault === 'generation') {
        expect($stage->state)->toBe('sending');
        DB::table('run_scientific_processing')->where('run_id', $run->id)->update(['lease_expires_at' => now()->subSecond()->format('Y-m-d H:i:s.uP')]);
        expect(app(ScientificProcessing::class)->recover())->toBe(0);
        $stage->refresh();
    }
    expect($receipt['publication_eligible'])->toBeFalse()->and($receipt['generation'])->toBe(1)
        ->and($receipt['request_sha256'])->toBe($stage->request_sha256)
        ->and($stage->state)->toBe('uncertain')->and($stage->result_body)->toBeNull()
        ->and($processing->persisted_bytes)->toBeGreaterThan(ScientificReceipt::reservation($processing->snapshot));
    $before = $stage->getAttributes();
    expect(app(ScientificProcessing::class)->recover())->toBe(0);
    providerAdvance($run);
    expect($stage->fresh()->getAttributes())->toBe($before);
    Http::assertSentCount(1);
    expect(Storage::disk('local')->allFiles('private/scientific-receipts'))->toHaveCount(1);
    $context = new ScientificContext($run->id, $stage->id, 1, 'obsolete');
    $same = new Illuminate\Http\Client\Response(new Response($receipt['http_status'], [], base64_decode($receipt['body_base64'])));
    expect(app(ScientificReceipt::class)->record($context, $same, false))->toBe($receipt);
    $different = new Illuminate\Http\Client\Response(new Response(200, [], '{}'));
    expect(fn () => app(ScientificReceipt::class)->record($context, $different, false))->toThrow(ScientificFailure::class, 'receipt_conflict');
    expect(app(ScientificReceipt::class)->read($processing, $stage))->toBe($receipt);
})->with(['revocation', 'lease', 'generation']);

test('a durable eligible receipt recovers the response boundary without another HTTP', function () {
    [$run] = providerAdmission();
    $cut = false;
    Event::listen(TransactionCommitted::class, function () use (&$cut, $run) {
        if ($cut || ScientificContext::current() === null) {
            return;
        }
        $stage = RunStage::query()->where('run_id', $run->id)->orderBy('position')->first();
        if ($stage?->state === 'response_recorded') {
            $cut = true;
            throw new RuntimeException('synthetic cut after response commit');
        }
    });
    providerAdvance($run);
    Event::forget(TransactionCommitted::class);
    $processing = RunScientificProcessing::query()->findOrFail($run->id);
    $stage = RunStage::query()->where('run_id', $run->id)->orderBy('position')->firstOrFail();
    expect($stage->state)->toBe('response_recorded');
    DB::table('run_scientific_processing')->where('run_id', $run->id)->update(['next_action_at' => now()->subSecond()->format('Y-m-d H:i:s.uP')]);
    expect(app(ScientificProcessing::class)->recover())->toBe(1);
    providerAdvance($run);
    expect($stage->fresh()->state)->toBe('completed');
    Http::assertSentCount(1);
});

test('quota errors retain usage status and retry metadata without automatic retry', function () {
    [$run] = providerAdmission();
    ScientificFixtures::fake($run, fn () => Http::response(['error' => ['status' => 'RESOURCE_EXHAUSTED']], 429, ['Retry-After' => '30']), providerContract: true);
    providerAdvance($run);
    $stage = RunStage::query()->where('run_id', $run->id)->orderBy('position')->firstOrFail();
    $receipt = app(ScientificReceipt::class)->read(RunScientificProcessing::query()->findOrFail($run->id), $stage);
    expect($receipt['provider'])->toMatchArray(['http_status' => 429, 'quota_limited' => true, 'retry_after_seconds' => 30, 'usage_status' => 'absent']);
    providerAdvance($run);
    Http::assertSentCount(1);
});

test('PostgreSQL accepts the explicit future live shape but rejects contradictory or incomplete profiles', function () {
    [$run, $processing] = providerAdmission();
    $live = [...$processing->snapshot, 'transport' => 'live', 'simulation_only' => false, 'provenance' => 'gemini_live'];
    DB::transaction(function () use ($run, $live) {
        DB::table('run_scientific_processing')->where('run_id', $run->id)->update(['snapshot' => json_encode($live), 'fingerprint' => ScientificProfile::fingerprint($live)]);
    });
    expect(fn () => providerAdvance($run))->toThrow(ScientificFailure::class, 'scientific_authorization_required');
    Http::assertNothingSent();
    foreach (['transport', 'limits', 'adapter', 'model', 'generation', 'authorization_ref'] as $missing) {
        $invalid = $live;
        unset($invalid[$missing]);
        expect(fn () => DB::transaction(fn () => DB::table('run_scientific_processing')->where('run_id', $run->id)->update(['snapshot' => json_encode($invalid)])))
            ->toThrow(QueryException::class);
    }
    $invalid = [...$live, 'simulation_only' => true];
    expect(fn () => DB::transaction(fn () => DB::table('run_scientific_processing')->where('run_id', $run->id)->update(['snapshot' => json_encode($invalid)])))
        ->toThrow(QueryException::class);
});

test('retrieval of another inventoried article cannot supply evidence to the requested P1', function () {
    [$run] = providerAdmission();
    $other = $run->runDocuments()->orderBy('id')->get()[1];
    ScientificFixtures::fake($run, function ($request) use ($run, $other) {
        if (isset($request['response_format'])) {
            return null;
        }
        $response = P1Fixtures::retrieval($run, $other->id);
        $response['model'] = 'gemini-3.5-flash-lite';

        return Http::response($response);
    }, providerContract: true);
    providerAdvance($run, 2);
    $selected = $run->runDocuments()->orderBy('id')->firstOrFail();
    $p1 = app(ScientificResults::class)->get($run->project->user, $run, 'P1', $selected->id);
    expect($p1['evidence'])->toBe([])->and($p1['facts'])->toBe([])
        ->and($p1['error'])->toBe('no_attributable_evidence');
    Http::assertSentCount(1);
});

test('provider science cannot promote partial blocked malformed or unexpected model output', function (string $fault) {
    [$run] = providerAdmission();
    ScientificFixtures::fake($run, function ($request) use ($fault) {
        if (! isset($request['response_format'])) {
            return null;
        }
        $response = P1Fixtures::envelope([]);
        $response['model'] = $fault === 'model' ? 'gemini-4-hydrogen' : 'gemini-3.5-flash-lite';
        if ($fault === 'incomplete') {
            $response['status'] = 'incomplete';
        }
        $response['steps'] = [['type' => 'model_output', 'content' => [['type' => 'text',
            'text' => $fault === 'blocked' ? 'Request blocked by provider policy.' : ($fault === 'json' ? '[{' : '[]')]]]];

        return Http::response($response);
    }, providerContract: true);
    providerAdvance($run, 2);
    $stage = RunStage::query()->where('run_id', $run->id)->where('stage', 'P1')->orderBy('position')->firstOrFail();
    expect($stage->state)->toBe('failed')->and($stage->response_body)->not->toBeNull()
        ->and($run->fresh()->status)->toBe(AnalysisRunStatus::Failed);
    Http::assertSentCount(2);
})->with(['incomplete', 'blocked', 'json', 'model']);

test('provider oversized and sensitive responses retain no unsafe receipt and cannot be replayed', function (string $fault) {
    [$run, $processing] = providerAdmission();
    ScientificFixtures::fake($run, fn () => Http::response($fault === 'size' ? str_repeat('x', 2097153) : '{"secret":"synthetic"}'), providerContract: true);
    providerAdvance($run);
    $stage = RunStage::query()->where('run_id', $run->id)->orderBy('position')->firstOrFail();
    expect($stage->response_body)->toBeNull()->and($stage->state)->toBeIn(['failed', 'uncertain'])
        ->and(Storage::disk('local')->allFiles('private/scientific-receipts'))->toBe([])
        ->and($processing->fresh()->requests_reserved)->toBe(1);
    providerAdvance($run);
    expect(app(ScientificProcessing::class)->recover())->toBe(0);
    Http::assertSentCount(1);
})->with(['size', 'sensitive']);

test('a cut after private receipt fsync recovers only eligible untampered bytes without another send', function (bool $tamper) {
    [$run, $processing] = providerAdmission();
    $block = true;
    $path = 'private/scientific-receipts/'.$run->id.'/'.$processing->fingerprint.'/'
        .RunStage::query()->where('run_id', $run->id)->orderBy('position')->firstOrFail()->id.'.enc';
    // Transient loss of DB transactions after fsync prevents both recording and failure handling.
    // No process termination or operational Linux claim is made by this controlled cut.
    DB::connection()->beforeStartingTransaction(function () use (&$block, $path) {
        if ($block && Storage::disk('local')->exists($path)) {
            throw new RuntimeException('synthetic DB outage after receipt');
        }
    });
    expect(fn () => providerAdvance($run))->toThrow(RuntimeException::class, 'synthetic DB outage after receipt');
    $block = false;
    $stage = RunStage::query()->where('run_id', $run->id)->orderBy('position')->firstOrFail();
    expect($stage->state)->toBe('sending')->and($stage->response_body)->toBeNull();
    $receipt = app(ScientificReceipt::class)->read($processing->fresh(), $stage);
    expect($receipt['publication_eligible'])->toBeTrue();
    DB::table('run_scientific_processing')->where('run_id', $run->id)->update(['lease_expires_at' => now()->subSecond()->format('Y-m-d H:i:s.uP')]);
    if ($tamper) {
        Storage::disk('local')->put($path, 'corrupted synthetic receipt');
        expect(fn () => app(ScientificProcessing::class)->recover())->toThrow(ScientificFailure::class, 'receipt_integrity');
        expect($stage->fresh()->state)->toBe('sending');
    } else {
        expect(app(ScientificProcessing::class)->recover())->toBe(1);
        providerAdvance($run);
        expect($stage->fresh()->state)->toBe('completed');
        expect(app(ScientificReceipt::class)->read($processing->fresh(), $stage->fresh()))->toBe($receipt);
    }
    Http::assertSentCount(1);
})->with([false, true]);

test('provider recovery cannot use a queue whose retry_after changed below its archived requirement', function () {
    [$run] = providerAdmission();
    config(['queue.connections.database.retry_after' => 90]);
    expect(fn () => providerAdvance($run))->toThrow(ScientificFailure::class, 'unsafe_queue_timing');
    Http::assertNothingSent();
});

test('native job keeps the historical fixed timeout and validates the provider timeout', function () {
    [$run, $processing] = providerAdmission();
    expect((new AdvanceScientificProcessing($run->id, 1))->timeout)->toBe(150);
    $historical = ScientificProfile::snapshot('gemini-4-hydrogen', 5);
    $historical['limits']['job_seconds'] = 999;
    DB::table('run_scientific_processing')->where('run_id', $run->id)->update([
        'snapshot' => json_encode($historical), 'fingerprint' => ScientificProfile::fingerprint($historical)]);
    expect((new AdvanceScientificProcessing($run->id, 1))->timeout)->toBe(60);
    Http::assertNothingSent();
});

test('a rejected HTTP 200 records sanitized diagnosis and original hash without body receipt refund or replay', function () {
    [$run, $processing] = providerAdmission();
    Log::spy();
    $raw = json_encode(['steps' => [['content' => [['text' => 'Bearer SYNTHETIC-NOT-A-CREDENTIAL']]]]]);
    ScientificFixtures::fake($run, fn () => Http::response($raw, 200), providerContract: true);
    providerAdvance($run);
    $stage = RunStage::query()->where('run_id', $run->id)->orderBy('position')->firstOrFail();
    $after = $processing->fresh();
    expect($stage->state)->toBe('failed')->and($stage->error_code)->toBe('sensitive_payload_rejected')
        ->and($stage->http_status)->toBe(200)->and($stage->response_sha256)->toBe(hash('sha256', $raw))
        ->and($stage->response_body)->toBeNull()->and($stage->result_body)->toBeNull()
        ->and($after->requests_reserved)->toBe(1)->and($after->output_tokens_reserved)->toBe(2048)
        ->and($after->persisted_bytes)->toBeGreaterThanOrEqual(ScientificReceipt::reservation($after->snapshot))
        ->and(Storage::disk('local')->allFiles('private/scientific-receipts'))->toBe([]);
    Log::shouldHaveReceived('warning')->once()->with('scientific_payload_rejected', [
        'rule' => 'text.bearer', 'location' => '$.steps[0].content[0].text', 'phase' => 'http_response', 'http_status' => 200,
        'body_bytes' => strlen($raw), 'body_sha256' => hash('sha256', $raw), 'run_id' => $run->id, 'stage_id' => $stage->id,
    ]);
    providerAdvance($run);
    expect(app(ScientificProcessing::class)->recover())->toBe(0)
        ->and($after->fresh()->only(['generation', 'requests_reserved', 'output_tokens_reserved', 'persisted_bytes']))
        ->toBe($after->only(['generation', 'requests_reserved', 'output_tokens_reserved', 'persisted_bytes']));
    Http::assertSentCount(1);
});

test('receipt integrity and the same credential barrier apply on read even to correctly reencrypted synthetic bytes', function () {
    [$run, $processing] = providerAdmission();
    providerAdvance($run);
    $stage = RunStage::query()->where('run_id', $run->id)->orderBy('position')->firstOrFail();
    $receipt = app(ScientificReceipt::class)->read($processing->fresh(), $stage);
    $body = json_decode(base64_decode($receipt['body_base64'], true), true);
    $body['steps'][0]['signature'] = base64_encode('{"secret":"SYNTHETIC-ONLY"}');
    $raw = json_encode($body);
    $receipt['body_base64'] = base64_encode($raw);
    $receipt['response_sha256'] = hash('sha256', $raw);
    $path = 'private/scientific-receipts/'.$run->id.'/'.$processing->fingerprint.'/'.$stage->id.'.enc';
    Storage::disk('local')->put($path, Crypt::encryptString(json_encode($receipt)));
    Log::spy();
    expect(fn () => app(ScientificReceipt::class)->read($processing->fresh(), $stage))
        ->toThrow(ScientificFailure::class, 'receipt_integrity');
    Log::shouldHaveReceived('warning')->once()->with('scientific_payload_rejected', Mockery::on(fn ($context) => $context['phase'] === 'receipt_read' && $context['rule'] === 'key.secret'
        && $context['body_sha256'] === hash('sha256', $raw) && ! str_contains(json_encode($context), 'SYNTHETIC-ONLY')));
    expect($stage->fresh()->state)->toBe('completed');
    Http::assertSentCount(1);
});

test('receipt recording independently rejects credentials without overwriting the original immutable receipt', function () {
    [$run, $processing] = providerAdmission();
    providerAdvance($run);
    $stage = RunStage::query()->where('run_id', $run->id)->orderBy('position')->firstOrFail();
    $processing->refresh();
    $receipt = app(ScientificReceipt::class)->read($processing, $stage);
    $raw = '{"authorization":"SYNTHETIC-ONLY"}';
    $context = new ScientificContext($run->id, $stage->id, $processing->generation, 'synthetic-token');
    $response = new Illuminate\Http\Client\Response(new Response(200, [], $raw));
    Log::spy();
    expect(fn () => app(ScientificReceipt::class)->record($context, $response, true))
        ->toThrow(ScientificFailure::class, 'sensitive_payload_rejected');
    Log::shouldHaveReceived('warning')->once()->with('scientific_payload_rejected', Mockery::on(fn ($context) => $context['phase'] === 'receipt_record' && $context['rule'] === 'key.authorization'
        && $context['body_sha256'] === hash('sha256', $raw) && $context['http_status'] === 200));
    expect(app(ScientificReceipt::class)->read($processing, $stage))->toBe($receipt);
    Http::assertSentCount(1);
});
