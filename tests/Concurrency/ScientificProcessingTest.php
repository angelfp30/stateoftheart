<?php

use App\Actions\CreateAnalysisRun;
use App\Actions\RequestScientificProcessing;
use App\Actions\RevokeScientificProcessing;
use App\Actions\TransitionAnalysisRun;
use App\Enums\AnalysisRunStatus;
use App\Jobs\AdvanceScientificProcessing;
use App\Models\AnalysisRun;
use App\Models\RunScientificProcessing;
use App\Models\RunStage;
use App\Models\User;
use App\Services\Analysis\ScientificFailure;
use App\Services\Analysis\ScientificProcessing;
use App\Services\Analysis\ScientificProfile;
use App\Services\Analysis\ScientificResults;
use App\Services\Extraction\P1Prompt;
use App\Services\FileSearch\FileSearchAdmission;
use App\Services\FileSearch\FileSearchCoordinationException;
use App\Services\FileSearch\FileSearchDocumentClock;
use App\Support\TestingDatabaseGuard;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Bus\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\EvidenceRetrievalFixtures;
use Tests\Support\FileSearchTrialFakeProvider;
use Tests\Support\P1Fixtures;
use Tests\Support\ScientificFixtures;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(DatabaseMigrations::class);
afterEach(fn () => Date::setTestNow(null));

function scientificAdvance(int $runId): void
{
    $processing = RunScientificProcessing::query()->findOrFail($runId);
    (new AdvanceScientificProcessing($runId, $processing->generation))->handle(app(ScientificProcessing::class));
}

test('integrated preparation to P4 is durable and cannot complete AnalysisRun before traceability', function () {
    [$run] = ScientificFixtures::ready();
    $owner = $run->project->user;
    app(RequestScientificProcessing::class)->handle($owner, $run, 'gemini-4-hydrogen');
    for ($i = 0; $i < 13; $i++) {
        scientificAdvance($run->id);
    }
    $processing = RunScientificProcessing::query()->findOrFail($run->id);
    expect($processing->error_code)->toBeNull()->and($processing->status)->toBe('active');
    $p4 = app(ScientificResults::class)->get($owner, $run, 'P4');
    expect($p4['technical_valid'])->toBeTrue()
        ->and($run->fresh()->status)->toBe(AnalysisRunStatus::Running)
        ->and($run->fresh()->error_code)->toBeNull()
        ->and($run->fresh()->configuration_snapshot['processing_enabled'])->toBeFalse()
        ->and(RunStage::query()->where('run_id', $run->id)->where('state', 'completed')->count())->toBe(13);
    Http::assertSentCount(13);
    expect(app(ScientificResults::class)->get($owner, $run, 'P4'))->toBe($p4);
    expect(fn () => $run->fresh()->forceFill(['status' => AnalysisRunStatus::Completed])->save())->toThrow(LogicException::class);
});

function scientificRequest(AnalysisRun $run): RunScientificProcessing
{
    return app(RequestScientificProcessing::class)->handle($run->project->user, $run, 'gemini-4-hydrogen');
}

function scientificConnection(): Connection
{
    $settings = config('database.connections.pgsql');
    TestingDatabaseGuard::assertConfiguration('testing', 'pgsql', $settings, false);
    $connection = DB::build($settings);
    TestingDatabaseGuard::assertIdentity($connection->selectOne('select current_database() as name')->name);
    $connection->statement("SET lock_timeout TO '200ms'");

    return $connection;
}

test('seven technical documents consume bounded budgets without becoming a functional quota', function () {
    [$run] = ScientificFixtures::ready(7);
    scientificRequest($run);
    for ($i = 0; $i < 17; $i++) {
        scientificAdvance($run->id);
    }
    $processing = RunScientificProcessing::query()->findOrFail($run->id);
    expect($processing->status)->toBe('active')->and($processing->requests_reserved)->toBe(17)
        ->and($processing->snapshot['limits']['requests'])->toBe(19)
        ->and($processing->input_bytes)->toBeLessThan(16777216)
        ->and($processing->persisted_bytes)->toBeLessThan(67108864);
    Http::assertSentCount(17);
    $p4 = app(ScientificResults::class)->get($run->project->user, $run, 'P4');
    expect($p4['technical_valid'])->toBeTrue()->and($p4['p3_result']['p2_result']['p1_results'])->toHaveCount(7);
    scientificMeasure($run, 'seven-technical');
});

function scientificMeasure(AnalysisRun $run, string $label): void
{
    $processing = RunScientificProcessing::query()->findOrFail($run->id);
    $stages = RunStage::query()->where('run_id', $run->id)->orderBy('position')->get();
    $measurement = ['label' => $label, 'simulation_only' => true, 'documents' => $run->runDocuments()->count(),
        'requests' => $processing->requests_reserved, 'input_bytes' => $processing->input_bytes, 'persisted_logical_bytes' => $processing->persisted_bytes,
        'output_tokens_reserved' => $processing->output_tokens_reserved, 'tokens_observed' => null, 'cost_observed' => null,
        'postgres_stage_column_bytes' => DB::selectOne('select sum(pg_column_size(rs)) as bytes from run_stages rs where run_id = ?', [$run->id])->bytes,
        'units' => $stages->map(fn ($stage) => ['stage' => $stage->stage, 'request_bytes' => strlen($stage->request_body ?? ''),
            'response_bytes' => $stage->response_body === null ? 0 : strlen(base64_decode($stage->response_body)),
            'result_bytes' => strlen($stage->result_body ?? '')])->all()];
    $directory = storage_path('app/private/scientific-integration-2');
    if (! is_dir($directory)) {
        mkdir($directory, 0700, true);
    }
    file_put_contents($directory.'/'.$label.'-prefix-capacity.json', json_encode($measurement, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
}

test('admission is immutable idempotent and duplicate generations never repeat HTTP', function () {
    [$run] = ScientificFixtures::ready();
    $first = scientificRequest($run);
    expect(scientificRequest($run)->fingerprint)->toBe($first->fingerprint);
    expect($first->fresh()->snapshot['prompts']['P1'])->toBe(P1Prompt::snapshot());
    expect(fn () => app(RequestScientificProcessing::class)->handle($run->project->user, $run, 'different-model'))->toThrow(ScientificFailure::class, 'admission_conflict');
    $job = new AdvanceScientificProcessing($run->id, 1);
    expect($job->connection)->toBe('database')->and($job->tries)->toBe(1);
    $job->handle(app(ScientificProcessing::class));
    $job->handle(app(ScientificProcessing::class));
    expect(scientificRequest($run)->fingerprint)->toBe($first->fingerprint);
    Http::assertSentCount(1);
    expect(fn () => $first->forceFill(['snapshot' => []])->save())->toThrow(LogicException::class);
    $stage = RunStage::query()->where('run_id', $run->id)->where('state', 'completed')->firstOrFail();
    expect(fn () => $stage->forceFill(['result_body' => '{}'])->save())->toThrow(LogicException::class);
    expect(fn () => app(TransitionAnalysisRun::class)->handle($run->project->user, $run, AnalysisRunStatus::Running, AnalysisRunStatus::Completed))->toThrow(LogicException::class);
});

test('lost dispatch recovery preserves completed extraction and frozen prompts', function () {
    [$run] = ScientificFixtures::ready();
    scientificRequest($run);
    scientificAdvance($run->id);
    $first = RunStage::query()->where('run_id', $run->id)->where('state', 'completed')->firstOrFail()->result_body;
    DB::table('run_scientific_processing')->where('run_id', $run->id)->update(['next_action_at' => now()->subSecond()->format('Y-m-d H:i:s.uP')]);
    expect(app(ScientificProcessing::class)->recover())->toBe(1);
    expect(app(ScientificProcessing::class)->recover())->toBe(0);
    for ($i = 1; $i < 13; $i++) {
        scientificAdvance($run->id);
    }
    Http::assertSentCount(13);
    expect(RunStage::query()->where('run_id', $run->id)->where('stage', 'F2.4')->orderBy('position')->firstOrFail()->result_body)->toBe($first);
    $snapshot = RunScientificProcessing::query()->findOrFail($run->id)->snapshot;
    Http::assertSent(fn ($request) => ($request['system_instruction'] ?? null) === $snapshot['prompts']['P1']['instruction']
        && $request['response_format']['schema'] === $snapshot['prompts']['P1']['schema']);
    $p4 = app(ScientificResults::class)->get($run->project->user, $run, 'P4');
    expect($p4['p1_p2_p3_inputs_sha256'])->toBe(hash('sha256', json_encode($p4['p3_result'], JSON_THROW_ON_ERROR)));
    if ($directory = getenv('EVIDENCE_CORPUS_PATH')) {
        // Read independent expectations only after all simulated model calls.
        $reference = json_decode(file_get_contents($directory.'/referencia_corpus.json'), true, 512, JSON_THROW_ON_ERROR);
        $text = implode("\n\n", array_column($p4['writing_blocks'], 'content'));
        expect($reference['documents'][0]['expected_effect_points'])->toBe(8)
            ->and($reference['documents'][1]['expected_effect_points'])->toBe(7)
            ->and($reference['documents'][2]['expected_effect_points'])->toBe(-3)
            ->and($text)->toContain('8 puntos [D1]', '7 puntos [D2]', 'reducción de 3 puntos [D3]',
                'sin tratarlos como réplicas idénticas', 'sin medidas de dispersión', 'Como agenda explícita [D5]', 'brecha inferida');
        $p3 = $p4['p3_result'];
        $opposition = array_values(array_filter($p3['p2_result']['findings'], fn ($finding) => $finding['proposal']['type'] === 'contradiction'))[0];
        $decisions = array_column($p3['selection_snapshot']['finding_decisions'], null, 'finding_ref');
        expect($decisions[$opposition['id']]['selected'])->toBeFalse()
            ->and($p4['writing_blocks'][0]['context_refs'])->toContain($opposition['id'])
            ->and($p4['writing_blocks'][0]['related_finding_refs'])->not->toContain($opposition['id']);
        file_put_contents(storage_path('app/private/scientific-integration-2/approved-p4-package.json'),
            json_encode($p4, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }
    scientificMeasure($run, getenv('EVIDENCE_CORPUS_PATH') ? 'approved-five' : 'portable-five');
});

test('HTTP holds no row locks and an expired lease cannot replace a live physical owner', function () {
    [$run] = ScientificFixtures::ready();
    scientificRequest($run);
    $connection = scientificConnection();
    ScientificFixtures::fake($run, function () use ($run, $connection) {
        expect(DB::transactionLevel())->toBe(0);
        $connection->transaction(function () use ($connection, $run) {
            $connection->select('select id from projects where id = ? for update nowait', [$run->project_id]);
            $connection->select('select id from analysis_runs where id = ? for update nowait', [$run->id]);
            $connection->select('select run_id from run_scientific_processing where run_id = ? for update nowait', [$run->id]);
            $connection->select('select id from run_stages where run_id = ? for update nowait', [$run->id]);
        });
        DB::table('run_scientific_processing')->where('run_id', $run->id)->update(['lease_expires_at' => now()->subSecond()->format('Y-m-d H:i:s.uP')]);
        expect(app(ScientificProcessing::class)->recover())->toBe(0);

        return null;
    });
    scientificAdvance($run->id);
    $row = RunStage::query()->where('run_id', $run->id)->orderBy('position')->firstOrFail();
    expect($row->state)->toBe('uncertain')->and($row->result_body)->toBeNull();
    expect(app(ScientificProcessing::class)->recover())->toBe(0);
    Http::assertSentCount(1);
});

test('recorded response survives an interruption and recovers with no additional HTTP', function () {
    [$run] = ScientificFixtures::ready();
    scientificRequest($run);
    $armed = true;
    Event::listen(TransactionCommitted::class, function () use ($run, &$armed) {
        if ($armed && RunStage::query()->where('run_id', $run->id)->where('state', 'response_recorded')->exists()) {
            $armed = false;
            throw new RuntimeException('Synthetic interruption after durable response.');
        }
    });
    scientificAdvance($run->id);
    expect(RunStage::query()->where('run_id', $run->id)->orderBy('position')->firstOrFail()->state)->toBe('response_recorded');
    DB::table('run_scientific_processing')->where('run_id', $run->id)->update(['next_action_at' => now()->subSecond()->format('Y-m-d H:i:s.uP')]);
    expect(app(ScientificProcessing::class)->recover())->toBe(1);
    scientificAdvance($run->id);
    expect(RunStage::query()->where('run_id', $run->id)->orderBy('position')->firstOrFail()->state)->toBe('completed');
    Http::assertSentCount(1);
});

test('interruption before sending can resume while abandoned sending remains uncertain', function (string $boundary) {
    [$run] = ScientificFixtures::ready();
    scientificRequest($run);
    $armed = true;
    Event::listen(TransactionCommitted::class, function () use ($run, $boundary, &$armed) {
        if ($armed && RunStage::query()->where('run_id', $run->id)->where('state', $boundary)->exists()) {
            $armed = false;
            throw new RuntimeException('Synthetic interruption.');
        }
    });
    scientificAdvance($run->id);
    Http::assertNothingSent();
    $stage = RunStage::query()->where('run_id', $run->id)->orderBy('position')->firstOrFail();
    if ($boundary === 'sending') {
        expect($stage->state)->toBe('uncertain');
        expect(app(ScientificProcessing::class)->recover())->toBe(0);
    } else {
        expect($stage->state)->toBe('prepared');
        DB::table('run_scientific_processing')->where('run_id', $run->id)->update(['next_action_at' => now()->subSecond()->format('Y-m-d H:i:s.uP')]);
        expect(app(ScientificProcessing::class)->recover())->toBe(1);
        scientificAdvance($run->id);
        Http::assertSentCount(1);
    }
})->with(['prepared', 'sending']);

test('revocation or cancellation during HTTP fences publication and blocks future sends', function (string $operation) {
    [$run] = ScientificFixtures::ready();
    scientificRequest($run);
    ScientificFixtures::fake($run, function () use ($run, $operation) {
        if ($operation === 'revoke') {
            app(RevokeScientificProcessing::class)->handle($run->project->user, $run);
        } else {
            app(TransitionAnalysisRun::class)->handle($run->project->user, $run, AnalysisRunStatus::Running, AnalysisRunStatus::Cancelled);
        }

        return null;
    });
    scientificAdvance($run->id);
    $processing = RunScientificProcessing::query()->findOrFail($run->id);
    expect($processing->status)->toBe($operation === 'revoke' ? 'revoked' : 'cancelled')
        ->and(RunStage::query()->where('run_id', $run->id)->where('state', 'completed')->count())->toBe(0)
        ->and(RunStage::query()->where('run_id', $run->id)->orderBy('position')->firstOrFail()->state)->toBe('uncertain');
    scientificAdvance($run->id);
    expect(app(ScientificProcessing::class)->recover())->toBe(0);
    Http::assertSentCount(1);
})->with(['revoke', 'cancel']);

test('a changed generation during HTTP cannot publish or automatically repeat its request', function () {
    [$run] = ScientificFixtures::ready();
    scientificRequest($run);
    ScientificFixtures::fake($run, function () use ($run) {
        DB::table('run_scientific_processing')->where('run_id', $run->id)->increment('generation');

        return null;
    });
    scientificAdvance($run->id);
    expect(RunStage::query()->where('run_id', $run->id)->where('state', 'completed')->count())->toBe(0);
    DB::table('run_scientific_processing')->where('run_id', $run->id)->update(['lease_expires_at' => now()->subSecond()->format('Y-m-d H:i:s.uP')]);
    expect(app(ScientificProcessing::class)->recover())->toBe(0);
    expect(RunStage::query()->where('run_id', $run->id)->orderBy('position')->firstOrFail()->state)->toBe('uncertain');
    Http::assertSentCount(1);
});

test('budgets stop before sending and do not trim evidence', function (string $counter, int $value) {
    [$run] = ScientificFixtures::ready();
    scientificRequest($run);
    DB::table('run_scientific_processing')->where('run_id', $run->id)->update([$counter => $value]);
    scientificAdvance($run->id);
    expect(RunScientificProcessing::query()->findOrFail($run->id)->status)->toBe('failed');
    Http::assertNothingSent();
    expect(RunStage::query()->where('run_id', $run->id)->orderBy('position')->firstOrFail()->result_body)->toBeNull();
})->with([['input_bytes', 16777216], ['persisted_bytes', 67108864], ['requests_reserved', 15], ['output_tokens_reserved', 124928]]);

test('oversized or sensitive response is not retained and cannot become a published result', function (string $kind) {
    [$run] = ScientificFixtures::ready();
    scientificRequest($run);
    $body = $kind === 'size' ? str_repeat('x', 2097153) : '{"api_key":"synthetic-secret-must-not-be-retained"}';
    ScientificFixtures::fake($run, fn () => Http::response($body));
    scientificAdvance($run->id);
    $stage = RunStage::query()->where('run_id', $run->id)->orderBy('position')->firstOrFail();
    expect($stage->state)->toBe('failed')->and($stage->response_body)->toBeNull()->and($stage->result_body)->toBeNull()
        ->and($stage->response_sha256)->toBe(hash('sha256', $body));
    Http::assertSentCount(1);
})->with(['size', 'secret']);

test('isolation and composite foreign keys reject another owner or another execution document', function () {
    [$run] = ScientificFixtures::ready();
    $other = User::factory()->create();
    expect(fn () => app(RequestScientificProcessing::class)->handle($other, $run, 'gemini-4-hydrogen'))->toThrow(AuthorizationException::class);
    scientificRequest($run);
    scientificAdvance($run->id);
    expect(fn () => app(ScientificResults::class)->get($other, $run, 'F2.4', $run->runDocuments()->first()->id))->toThrow(AuthorizationException::class);
    $otherRun = app(CreateAnalysisRun::class)->handle($run->project->user, $run->project,
        $run->runDocuments()->pluck('document_id')->all(), (string) Str::uuid());
    expect(fn () => DB::table('run_stages')->insert(['run_id' => $run->id, 'run_document_id' => $otherRun->runDocuments()->first()->id,
        'stage' => 'F2.4', 'position' => 30, 'state' => 'pending', 'created_at' => now(), 'updated_at' => now()]))->toThrow(QueryException::class);
    expect(fn () => app(ScientificResults::class)->get($run->project->user, $otherRun, 'F2.4', $run->runDocuments()->first()->id))->toThrow(ModelNotFoundException::class);
});

test('cleaning an admitted execution requires stopping science and preserves historical results', function () {
    [$run,$preparation] = ScientificFixtures::ready();
    scientificRequest($run);
    scientificAdvance($run->id);
    $selected = $run->runDocuments()->firstOrFail();
    $before = app(ScientificResults::class)->get($run->project->user, $run, 'F2.4', $selected->id);
    config(['file_search.simulate_cleanup' => true, 'file_search.allow_real' => true]);
    expect(fn () => app(FileSearchAdmission::class)->cleanup($run->project->user, $run->id))
        ->toThrow(FileSearchCoordinationException::class, 'scientific_processing_active');
    config(['file_search.allow_real' => false]);
    app(RevokeScientificProcessing::class)->handle($run->project->user, $run);
    config(['file_search.allow_real' => true]);
    $provider = new FileSearchTrialFakeProvider($run->id);
    Http::fake(['https://generativelanguage.googleapis.com/*' => $provider(...)]);
    // First call requires explicit consent for an active document; later calls retain the same cleanup cursor.
    for ($i = 0; $i < 30 && $preparation->fresh()->cleanup_status->value !== 'completed'; $i++) {
        $now = $preparation->fresh()->getAttribute('next_action_at');
        $clock = app(FileSearchDocumentClock::class);
        $clock->elapsed += 2;
        if ($now !== null) {
            $clock->elapsed += max(0, $clock->now()->diffInSeconds($now, false));
        }
        app(FileSearchAdmission::class)->cleanup($run->project->user, $run->id,
            resume: $preparation->fresh()->cleanup_status->value !== 'not_requested', documentConsent: true);
    }
    expect($preparation->fresh()->cleanup_status->value)->toBe('completed');
    expect(app(ScientificResults::class)->get($run->project->user, $run, 'F2.4', $selected->id))->toBe($before);
});

test('an opted in documentary preparation wakes science without starting it before ready', function () {
    [$run] = EvidenceRetrievalFixtures::ready(P1Fixtures::samples(), function ($run) {
        scientificRequest($run);
        expect($run->fresh()->status)->toBe(AnalysisRunStatus::Queued)
            ->and(RunScientificProcessing::query()->findOrFail($run->id)->status)->toBe('waiting');
        expect(RunStage::query()->where('run_id', $run->id)->where('state', '!=', 'pending')->count())->toBe(0);
    });
    $processing = RunScientificProcessing::query()->findOrFail($run->id);
    expect($processing->generation)->toBeGreaterThan(1)->and($run->fresh()->status)->toBe(AnalysisRunStatus::Queued);
    Bus::assertDispatched(AdvanceScientificProcessing::class,
        fn ($job) => $job->runId === $run->id && $job->generation === $processing->generation);
    ScientificFixtures::fake($run);
    scientificAdvance($run->id);
    Http::assertSentCount(1);
});

test('archived prompt content is used verbatim and an oversized frozen request is rejected', function (bool $oversized) {
    [$run] = ScientificFixtures::ready();
    scientificRequest($run);
    $processing = RunScientificProcessing::query()->findOrFail($run->id);
    $snapshot = $processing->snapshot;
    $instruction = $oversized ? str_repeat('x', 2097153) : $snapshot['prompts']['F2.4']['instruction'].' Archived simulation variant.';
    $snapshot['prompts']['F2.4']['instruction'] = $instruction;
    $snapshot['prompts']['F2.4']['version'] = 'archived-test-v1';
    $snapshot['prompts']['F2.4']['content_hash'] = hash('sha256', $instruction);
    // Controlled archived-fixture setup: no public mutation/import API exists.
    DB::table('run_scientific_processing')->where('run_id', $run->id)->update([
        'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR), 'fingerprint' => ScientificProfile::fingerprint($snapshot)]);
    scientificAdvance($run->id);
    if ($oversized) {
        Http::assertNothingSent();
        expect(RunScientificProcessing::query()->findOrFail($run->id)->error_code)->toBe('scientific_request_budget');
    } else {
        Http::assertSent(fn ($request) => $request['system_instruction'] === $instruction);
        expect(RunStage::query()->where('run_id', $run->id)->orderBy('position')->firstOrFail()->state)->toBe('completed');
    }
})->with([false, true]);

test('deadline is fixed across recovery and input changes cannot publish stale results', function (string $case) {
    [$run] = ScientificFixtures::ready();
    scientificRequest($run);
    if ($case === 'deadline') {
        scientificAdvance($run->id);
        DB::table('run_scientific_processing')->where('run_id', $run->id)->update([
            'deadline_at' => now()->subSecond()->format('Y-m-d H:i:s.uP'), 'next_action_at' => now()->subSecond()->format('Y-m-d H:i:s.uP')]);
        expect(app(ScientificProcessing::class)->recover())->toBe(0);
        expect(RunScientificProcessing::query()->findOrFail($run->id)->error_code)->toBe('scientific_deadline');
    } else {
        ScientificFixtures::fake($run, function () use ($run) {
            $document = $run->runDocuments()->firstOrFail()->document;
            Storage::disk('documents')->put($document->private_path, 'Synthetic alteration.');

            return null;
        });
        scientificAdvance($run->id);
        expect(RunStage::query()->where('run_id', $run->id)->where('state', 'completed')->count())->toBe(0);
        Http::assertSentCount(1);
    }
})->with(['deadline', 'original']);

test('transport and HTTP failures retain uncertainty or the recorded rejection without retrying', function (string $kind) {
    [$run] = ScientificFixtures::ready();
    scientificRequest($run);
    ScientificFixtures::fake($run, function () use ($kind) {
        if ($kind === 'connection') {
            throw new ConnectionException('Synthetic uncertainty.');
        }

        return Http::response('Synthetic provider failure.', 503);
    });
    scientificAdvance($run->id);
    $stage = RunStage::query()->where('run_id', $run->id)->orderBy('position')->firstOrFail();
    expect($stage->state)->toBe($kind === 'connection' ? 'uncertain' : 'failed')
        ->and($stage->result_body)->toBeNull();
    if ($kind === 'http') {
        expect(base64_decode($stage->response_body))->toBe('Synthetic provider failure.')->and($stage->http_status)->toBe(503);
    }
    scientificAdvance($run->id);
    expect(app(ScientificProcessing::class)->recover())->toBe(0);
    expect(RunScientificProcessing::query()->findOrFail($run->id)->requests_reserved)->toBe(1);
})->with(['connection', 'http']);

test('database queue persists only identifiers and executes one scientific unit', function () {
    [$run] = ScientificFixtures::ready();
    Bus::swap(new Dispatcher(app(), fn ($connection) => app('queue')->connection($connection)));
    scientificRequest($run);
    $queue = app('queue')->connection('database');
    expect($queue->size())->toBe(1);
    $payload = DB::table('jobs')->first()->payload;
    expect($payload)->not->toContain('system_instruction')->not->toContain($run->topic_snapshot);
    $job = $queue->pop();
    $job->fire();
    expect(RunStage::query()->where('run_id', $run->id)->where('state', 'completed')->count())->toBe(1);
    expect($queue->size())->toBe(1);
    Http::assertSentCount(1);
});

test('failed admission rolls back all units and dispatch intent atomically', function () {
    [$run] = ScientificFixtures::ready();
    RunStage::creating(function ($stage) {
        if ($stage->stage === 'P2') {
            throw new RuntimeException('Synthetic local persistence failure.');
        }
    });
    expect(fn () => scientificRequest($run))->toThrow(RuntimeException::class);
    expect(RunScientificProcessing::query()->count())->toBe(0)->and(RunStage::query()->count())->toBe(0);
    Bus::assertNotDispatched(AdvanceScientificProcessing::class);
    Http::assertNothingSent();
});

test('an unavailable original cannot record the first scientific start', function () {
    [$run] = ScientificFixtures::ready();
    scientificRequest($run);
    $document = $run->runDocuments()->firstOrFail()->document;
    Storage::disk('documents')->put($document->private_path, 'Synthetic alteration before first job.');
    scientificAdvance($run->id);
    expect($run->fresh()->started_at)->toBeNull()->and($run->fresh()->status)->toBe(AnalysisRunStatus::Failed)
        ->and(RunScientificProcessing::query()->findOrFail($run->id)->error_code)->toBe('scientific_inputs_unavailable');
    Http::assertNothingSent();
});

test('private reader rejects tampered persisted transport bytes', function (string $column) {
    [$run] = ScientificFixtures::ready();
    scientificRequest($run);
    scientificAdvance($run->id);
    $stage = RunStage::query()->where('run_id', $run->id)->orderBy('position')->firstOrFail();
    DB::table('run_stages')->where('id', $stage->id)->update([$column => $column === 'response_body' ? base64_encode('Altered.') : '{}']);
    expect(fn () => app(ScientificResults::class)->get($run->project->user, $run, 'F2.4', $stage->run_document_id))
        ->toThrow(ScientificFailure::class, 'transport_record_integrity');
})->with(['request_body', 'response_body']);
