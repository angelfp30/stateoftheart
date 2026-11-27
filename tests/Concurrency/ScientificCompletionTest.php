<?php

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
use App\Services\Claims\P6Prompt;
use App\Services\FileSearch\FileSearchAdmission;
use App\Services\FileSearch\FileSearchDocumentClock;
use App\Services\Utilization\P5Prompt;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\Support\FileSearchTrialFakeProvider;
use Tests\Support\P1Fixtures;
use Tests\Support\P5Fixtures;
use Tests\Support\P6Fixtures;
use Tests\Support\ScientificFixtures;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(DatabaseMigrations::class);
afterEach(fn () => Date::setTestNow(null));

function tailAdvance(AnalysisRun $run, int $count = 1): void
{
    for ($i = 0; $i < $count; $i++) {
        $processing = RunScientificProcessing::query()->findOrFail($run->id);
        (new AdvanceScientificProcessing($run->id, $processing->generation))->handle(app(ScientificProcessing::class));
    }
}

function tailPrefix(): AnalysisRun
{
    [$run] = ScientificFixtures::ready();
    app(RequestScientificProcessing::class)->handle($run->project->user, $run, 'gemini-4-hydrogen');
    tailAdvance($run, 13);
    expect(RunStage::query()->where('run_id', $run->id)->where('state', 'completed')->count())->toBe(13);

    return $run;
}

function tailDue(AnalysisRun $run): void
{
    DB::table('run_scientific_processing')->where('run_id', $run->id)->update([
        'next_action_at' => now()->subSecond()->format('Y-m-d H:i:s.uP'),
    ]);
}

test('complete C3 C4 C6 scientific pipeline retains exact P4 and measures cumulative budgets', function (int $documents) {
    [$run] = ScientificFixtures::ready($documents);
    $owner = $run->project->user;
    app(RequestScientificProcessing::class)->handle($owner, $run, 'gemini-4-hydrogen');
    tailAdvance($run, 2 * $documents + 3);
    $p4 = app(ScientificResults::class)->get($owner, $run, 'P4');
    $prefix = RunStage::query()->where('run_id', $run->id)->where('state', 'completed')->orderBy('position')->get()->map->getAttributes()->all();
    $started = $run->fresh()->started_at;
    $deadline = RunScientificProcessing::query()->findOrFail($run->id)->deadline_at;
    tailAdvance($run, 2);
    $processing = RunScientificProcessing::query()->findOrFail($run->id);
    expect($processing->status)->toBe('completed')->and($processing->error_code)->toBeNull()
        ->and($run->fresh()->status)->toBe(AnalysisRunStatus::Completed)
        ->and($run->fresh()->started_at->equalTo($started))->toBeTrue()
        ->and($processing->deadline_at->equalTo($deadline))->toBeTrue()
        ->and($run->fresh()->configuration_snapshot['processing_enabled'])->toBeFalse()
        ->and($processing->requests_reserved)->toBe(2 * $documents + 5)
        ->and($processing->output_tokens_reserved)->toBe(10240 * $documents + 73728)
        ->and($processing->input_bytes)->toBeLessThan(16777216)->and($processing->persisted_bytes)->toBeLessThan(67108864);
    $p5 = app(ScientificResults::class)->get($owner, $run, 'P5');
    $p6 = app(ScientificResults::class)->get($owner, $run, 'P6');
    expect($p5['technical_valid'])->toBeTrue()->and($p6['technical_valid'])->toBeTrue()
        ->and($p6['scientifically_approved'])->toBeFalse()->and($p6['semantic_review'])->toBe('required')
        ->and($p6['p5_result'])->toBe($p5)->and($p5['p4_result'])->toBe($p4)
        ->and($p6['blocks_sha256'])->toBe($p4['blocks_sha256'])
        ->and($p5['p1_p2_p3_p4_inputs_sha256'])->toBe(hash('sha256', json_encode($p4, JSON_THROW_ON_ERROR)))
        ->and($p6['p1_p2_p3_p4_p5_inputs_sha256'])->toBe(hash('sha256', json_encode($p5, JSON_THROW_ON_ERROR)))
        ->and(RunStage::query()->where('run_id', $run->id)->where('position', '<=', 2 * $documents + 3)->orderBy('position')->get()->map->getAttributes()->all())->toBe($prefix);
    foreach ([$p5, $p6] as $package) {
        $input = json_decode($package['request']['input'], true, 512, JSON_THROW_ON_ERROR);
        expect($input['writing_blocks'])->toBe($p4['writing_blocks'])->and($input['blocks_sha256'])->toBe($p4['blocks_sha256']);
    }
    Http::assertSentCount(2 * $documents + 5);
    tailAdvance($run, 2);
    expect(app(ScientificProcessing::class)->recover())->toBe(0);
    Http::assertSentCount(2 * $documents + 5);
    expect(fn () => app(ScientificResults::class)->get(User::factory()->create(), $run, 'P6'))->toThrow(AuthorizationException::class);
    if ($documents === 5 && ($directory = getenv('EVIDENCE_CORPUS_PATH'))) {
        // Independent corpus answers are consulted after the simulator, never used to manufacture responses.
        $reference = json_decode(file_get_contents($directory.'/referencia_corpus.json'), true, 64, JSON_THROW_ON_ERROR);
        foreach ([0 => ['8 puntos [D1]', 8], 1 => ['7 puntos [D2]', 7], 2 => ['reducción de 3 puntos [D3]', -3]] as $index => [$quote, $effect]) {
            expect($reference['documents'][$index]['expected_effect_points'])->toBe($effect);
            $claim = array_values(array_filter($p6['claims'], fn ($row) => $row['source_text'] === $quote))[0];
            expect($claim['evidence_links'])->not->toBeEmpty();
            foreach ($claim['evidence_links'] as $link) {
                expect($link['document_ref'])->toBe($p4['p3_result']['p2_result']['p1_results'][$index]['document_ref'])
                    ->and($link['page_nullable'])->toBe($reference['documents'][$index]['expected_fields']['C06']['page']);
            }
        }
    }
    $stages = RunStage::query()->where('run_id', $run->id)->orderBy('position')->get();
    $measurement = ['simulation_only' => true, 'documents' => $documents, 'calls' => $processing->requests_reserved,
        'input_bytes' => $processing->input_bytes, 'persisted_logical_bytes' => $processing->persisted_bytes,
        'output_tokens_reserved' => $processing->output_tokens_reserved, 'tokens_observed' => null, 'cost_observed' => null,
        'units' => $stages->map(fn ($stage) => ['stage' => $stage->stage, 'request_bytes' => strlen($stage->request_body ?? ''),
            'response_bytes' => strlen(base64_decode($stage->response_body ?? '')), 'result_bytes' => strlen($stage->result_body ?? '')])->all()];
    $label = $documents === 7 ? 'seven-technical' : (getenv('EVIDENCE_CORPUS_PATH') ? 'approved-five' : 'portable-five');
    $directory = storage_path('app/private/scientific-integration-2');
    if (! is_dir($directory)) {
        mkdir($directory, 0700, true);
    }
    file_put_contents($directory.'/'.$label.'-capacity.json', json_encode($measurement, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
})->with([5, 7]);

test('P5 failure or uncertainty preserves diagnostics and permits valid P6 without global success', function (string $kind) {
    $run = tailPrefix();
    $p4 = app(ScientificResults::class)->get($run->project->user, $run, 'P4');
    ScientificFixtures::fake($run, function ($request) use ($kind) {
        if (($request['system_instruction'] ?? null) !== P5Prompt::INSTRUCTION) {
            return null;
        }
        if ($kind === 'connection') {
            throw new ConnectionException('Synthetic uncertainty.');
        }

        return match ($kind) {
            'http' => Http::response('Synthetic rejection.', 503),
            'sensitive' => Http::response('{"api_key":"synthetic-secret-must-not-be-retained"}'),
            'oversized' => Http::response(str_repeat('x', 2097153)),
            default => Http::response(P1Fixtures::envelope(['invalid' => true])),
        };
    });
    tailAdvance($run, 2);
    $p5row = RunStage::query()->where('run_id', $run->id)->where('stage', 'P5')->firstOrFail();
    expect($p5row->state)->toBe($kind === 'connection' ? 'uncertain' : 'failed')
        ->and(RunStage::query()->where('run_id', $run->id)->where('stage', 'P6')->firstOrFail()->state)->toBe('completed')
        ->and($run->fresh()->status)->toBe(AnalysisRunStatus::Failed)
        ->and($run->fresh()->error_code)->toBe('mandatory_results_incomplete');
    $p6 = app(ScientificResults::class)->get($run->project->user, $run, 'P6');
    expect($p6['technical_valid'])->toBeTrue()->and($p6['p5_result']['technical_valid'])->toBeFalse()
        ->and($p6['p5_result']['p4_result'])->toBe($p4);
    if ($kind === 'sensitive') {
        expect($p5row->response_body)->toBeNull()->and($p5row->result_body)->toBeNull();
    }
    $reserved = RunScientificProcessing::query()->findOrFail($run->id)->requests_reserved;
    tailAdvance($run);
    tailDue($run);
    expect(app(ScientificProcessing::class)->recover())->toBe(0)
        ->and(RunScientificProcessing::query()->findOrFail($run->id)->requests_reserved)->toBe($reserved);
})->with(['http', 'schema', 'connection', 'sensitive', 'oversized']);

test('P6 failure or unknown outcome cannot close successfully and never replays', function (string $kind) {
    $run = tailPrefix();
    tailAdvance($run);
    ScientificFixtures::fake($run, function ($request) use ($kind) {
        if (($request['system_instruction'] ?? null) !== P6Prompt::INSTRUCTION) {
            return null;
        }
        if ($kind === 'connection') {
            throw new ConnectionException('Synthetic uncertainty.');
        }

        return $kind === 'http' ? Http::response('Synthetic rejection.', 503) : Http::response(P1Fixtures::envelope(['invalid' => true]));
    });
    tailAdvance($run);
    $row = RunStage::query()->where('run_id', $run->id)->where('stage', 'P6')->firstOrFail();
    expect($row->state)->toBe($kind === 'connection' ? 'uncertain' : 'failed')
        ->and($run->fresh()->status)->not->toBe(AnalysisRunStatus::Completed);
    tailDue($run);
    expect(app(ScientificProcessing::class)->recover())->toBe(0);
    tailAdvance($run);
    expect(RunScientificProcessing::query()->findOrFail($run->id)->requests_reserved)->toBe(15);
    Http::assertSentCount($kind === 'connection' ? 0 : 1);
})->with(['http', 'schema', 'connection']);

test('P5 and P6 durable response recovery uses identical requests and no repeated HTTP', function (string $phase) {
    $run = tailPrefix();
    if ($phase === 'P6') {
        tailAdvance($run);
    }
    $armed = true;
    Event::listen(TransactionCommitted::class, function () use ($run, $phase, &$armed) {
        if ($armed && RunStage::query()->where('run_id', $run->id)->where('stage', $phase)->where('state', 'response_recorded')->exists()) {
            $armed = false;
            throw new RuntimeException('Synthetic interruption after durable response.');
        }
    });
    tailAdvance($run);
    $row = RunStage::query()->where('run_id', $run->id)->where('stage', $phase)->firstOrFail();
    expect($row->state)->toBe('response_recorded');
    $bytes = $row->request_body;
    $reserved = RunScientificProcessing::query()->findOrFail($run->id)->requests_reserved;
    tailDue($run);
    expect(app(ScientificProcessing::class)->recover())->toBe(1);
    tailAdvance($run);
    expect($row->fresh()->state)->toBe('completed')->and($row->fresh()->request_body)->toBe($bytes)
        ->and(RunScientificProcessing::query()->findOrFail($run->id)->requests_reserved)->toBe($reserved);
    Http::assertSentCount($phase === 'P5' ? 14 : 15);
    if ($phase === 'P5') {
        tailAdvance($run);
    }
    expect($run->fresh()->status)->toBe(AnalysisRunStatus::Completed);
})->with(['P5', 'P6']);

test('compatible awaiting continuation is durable idempotent and keeps frozen settings', function () {
    $run = tailPrefix();
    $processing = RunScientificProcessing::query()->findOrFail($run->id);
    $snapshot = $processing->getRawOriginal('snapshot');
    $deadline = $processing->deadline_at;
    DB::table('analysis_runs')->where('id', $run->id)->update(['status' => 'interrupted', 'error_code' => 'integration_pending', 'interrupted_at' => now()->format('Y-m-d H:i:s.uP')]);
    DB::table('run_scientific_processing')->where('run_id', $run->id)->update(['status' => 'awaiting_p5_p6', 'next_action_at' => null]);
    expect(app(ScientificProcessing::class)->recover())->toBe(1)->and(app(ScientificProcessing::class)->recover())->toBe(0);
    $admitted = app(RequestScientificProcessing::class)->handle($run->project->user, $run, 'gemini-4-hydrogen');
    expect($admitted->getRawOriginal('snapshot'))->toBe($snapshot)->and($admitted->deadline_at->equalTo($deadline))->toBeTrue();
    tailAdvance($run, 2);
    expect($run->fresh()->status)->toBe(AnalysisRunStatus::Completed);
    Http::assertSentCount(15);
});

function tailLegacy(): AnalysisRun
{
    $run = tailPrefix();
    $processing = RunScientificProcessing::query()->findOrFail($run->id);
    $snapshot = $processing->snapshot;
    $snapshot['implementation_version'] = 1;
    unset($snapshot['prompts']['P5'], $snapshot['prompts']['P6']);
    // Exact legacy fixture; administrative SQL is not an admission mutation API.
    RunStage::query()->where('run_id', $run->id)->whereIn('stage', ['P5', 'P6'])->toBase()->delete();
    DB::table('analysis_runs')->where('id', $run->id)->update(['status' => 'interrupted', 'error_code' => 'integration_pending', 'interrupted_at' => now()->format('Y-m-d H:i:s.uP')]);
    DB::table('run_scientific_processing')->where('run_id', $run->id)->update(['snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
        'fingerprint' => ScientificProfile::fingerprint($snapshot), 'status' => 'awaiting_p5_p6', 'next_action_at' => null]);

    return $run->fresh();
}

test('increment one awaiting admission explicitly freezes only new tail prompts and completes without rebuilding P4', function () {
    $run = tailLegacy();
    $processing = RunScientificProcessing::query()->findOrFail($run->id);
    $before = $processing->getAttributes();
    $p4 = app(ScientificResults::class)->get($run->project->user, $run, 'P4');
    expect(fn () => tailAdvance($run))->toThrow(ScientificFailure::class, 'incompatible_tail_snapshot');
    expect(app(ScientificProcessing::class)->recover())->toBe(0)->and($processing->fresh()->getAttributes())->toBe($before);
    $continued = app(RequestScientificProcessing::class)->handle($run->project->user, $run, 'gemini-4-hydrogen');
    $tail = $continued->getRawOriginal('continuation_snapshot');
    expect($continued->getRawOriginal('snapshot'))->toBe($before['snapshot'])
        ->and($continued->fingerprint)->toBe($before['fingerprint'])
        ->and($continued->deadline_at->format('Y-m-d H:i:s.uP'))->toBe($processing->deadline_at->format('Y-m-d H:i:s.uP'))
        ->and($continued->requests_reserved)->toBe(13)
        ->and($continued->persisted_bytes)->toBe($processing->persisted_bytes + strlen($tail))
        ->and($continued->continuation_snapshot['prompts']['P5'])->toBe(P5Prompt::snapshot())
        ->and($continued->continuation_snapshot['prompts']['P6'])->toBe(P6Prompt::snapshot());
    expect(app(RequestScientificProcessing::class)->handle($run->project->user, $run, 'gemini-4-hydrogen')->getRawOriginal('continuation_snapshot'))->toBe($tail);
    expect(fn () => $continued->fresh()->forceFill(['continuation_snapshot' => []])->save())->toThrow(LogicException::class);
    tailAdvance($run);
    tailDue($run);
    expect(app(ScientificProcessing::class)->recover())->toBe(1);
    tailAdvance($run);
    expect($run->fresh()->status)->toBe(AnalysisRunStatus::Completed)
        ->and($processing->fresh()->getRawOriginal('snapshot'))->toBe($before['snapshot'])
        ->and($processing->fresh()->getRawOriginal('continuation_snapshot'))->toBe($tail)
        ->and(app(ScientificResults::class)->get($run->project->user, $run, 'P4'))->toBe($p4);
    Http::assertSentCount(15);
});

test('legacy continuation cannot override expiry revocation unknown implementation or frozen identity', function (string $kind) {
    $run = tailLegacy();
    $processing = RunScientificProcessing::query()->findOrFail($run->id);
    if ($kind === 'expiry') {
        DB::table('run_scientific_processing')->where('run_id', $run->id)->update(['deadline_at' => now()->subSecond()->format('Y-m-d H:i:s.uP')]);
    } elseif ($kind === 'revocation') {
        app(RevokeScientificProcessing::class)->handle($run->project->user, $run);
    } else {
        $snapshot = $processing->snapshot;
        $snapshot[$kind === 'implementation' ? 'implementation_version' : 'model'] = $kind === 'implementation' ? 99 : 'changed-model';
        DB::table('run_scientific_processing')->where('run_id', $run->id)->update(['snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR)]);
    }
    $before = $processing->fresh()->getAttributes();
    expect(fn () => app(RequestScientificProcessing::class)->handle($run->project->user, $run, 'gemini-4-hydrogen'))->toThrow(ScientificFailure::class);
    expect($processing->fresh()->getAttributes())->toBe($before)->and($processing->fresh()->continuation_snapshot)->toBeNull();
    Http::assertSentCount(13);
})->with(['expiry', 'revocation', 'implementation', 'identity']);

test('tail cancellation revocation lease loss or generation change fences publication', function (string $phase, string $operation) {
    $run = tailPrefix();
    if ($phase === 'P6') {
        tailAdvance($run);
    }
    $generation = RunScientificProcessing::query()->findOrFail($run->id)->generation;
    ScientificFixtures::fake($run, function () use ($run, $operation) {
        expect(DB::transactionLevel())->toBe(0);
        match ($operation) {
            'cancel' => app(TransitionAnalysisRun::class)->handle($run->project->user, $run, AnalysisRunStatus::Running, AnalysisRunStatus::Cancelled),
            'revoke' => app(RevokeScientificProcessing::class)->handle($run->project->user, $run),
            'lease' => DB::table('run_scientific_processing')->where('run_id', $run->id)->update(['lease_expires_at' => now()->subSecond()->format('Y-m-d H:i:s.uP')]),
            'generation' => DB::table('run_scientific_processing')->where('run_id', $run->id)->increment('generation'),
        };

        return null;
    });
    tailAdvance($run);
    $row = RunStage::query()->where('run_id', $run->id)->where('stage', $phase)->firstOrFail();
    expect($row->result_body)->toBeNull()->and($row->state)->not->toBe('completed')
        ->and($run->fresh()->status)->not->toBe(AnalysisRunStatus::Completed);
    (new AdvanceScientificProcessing($run->id, $generation))->handle(app(ScientificProcessing::class));
    Http::assertSentCount(1);
})->with(['P5', 'P6'])->with(['cancel', 'revoke', 'lease', 'generation']);

test('P4 persisted corruption prevents tail publication without rewriting the prefix', function () {
    $run = tailPrefix();
    $p4 = RunStage::query()->where('run_id', $run->id)->where('stage', 'P4')->firstOrFail();
    DB::table('run_stages')->where('id', $p4->id)->update(['result_body' => '{}']);
    tailAdvance($run);
    Http::assertSentCount(13);
    expect($run->fresh()->status)->not->toBe(AnalysisRunStatus::Completed)
        ->and($p4->fresh()->result_body)->toBe('{}')
        ->and(RunStage::query()->where('run_id', $run->id)->where('stage', 'P5')->firstOrFail()->result_body)->toBeNull();
});

test('terminal scientific history remains authorized and identical after documentary cleanup', function () {
    $run = tailPrefix();
    tailAdvance($run, 2);
    $before = app(ScientificResults::class)->get($run->project->user, $run, 'P6');
    $preparation = $run->fileSearch;
    config(['file_search.simulate_cleanup' => true, 'file_search.allow_real' => true]);
    $provider = new FileSearchTrialFakeProvider($run->id);
    Http::fake(['https://generativelanguage.googleapis.com/*' => $provider(...)]);
    for ($i = 0; $i < 30 && $preparation->fresh()->cleanup_status->value !== 'completed'; $i++) {
        $clock = app(FileSearchDocumentClock::class);
        $clock->elapsed += 2;
        if (($next = $preparation->fresh()->getAttribute('next_action_at')) !== null) {
            $clock->elapsed += max(0, $clock->now()->diffInSeconds($next, false));
        }
        app(FileSearchAdmission::class)->cleanup($run->project->user, $run->id,
            resume: $preparation->fresh()->cleanup_status->value !== 'not_requested', documentConsent: true);
    }
    expect($preparation->fresh()->cleanup_status->value)->toBe('completed')
        ->and(app(ScientificResults::class)->get($run->project->user, $run, 'P6'))->toBe($before)
        ->and($run->fresh()->status)->toBe(AnalysisRunStatus::Completed);
});

test('tail interruption before sending is recoverable and abandoned sending is never replayed', function (string $phase, string $boundary) {
    $run = tailPrefix();
    if ($phase === 'P6') {
        tailAdvance($run);
    }
    $calls = $phase === 'P5' ? 13 : 14;
    $armed = true;
    Event::listen(TransactionCommitted::class, function () use ($run, $phase, $boundary, &$armed) {
        if ($armed && RunStage::query()->where('run_id', $run->id)->where('stage', $phase)->where('state', $boundary)->exists()) {
            $armed = false;
            throw new RuntimeException('Synthetic boundary interruption.');
        }
    });
    tailAdvance($run);
    Http::assertSentCount($calls);
    $row = RunStage::query()->where('run_id', $run->id)->where('stage', $phase)->firstOrFail();
    if ($boundary === 'prepared') {
        expect($row->state)->toBe('prepared');
        tailDue($run);
        expect(app(ScientificProcessing::class)->recover())->toBe(1);
        tailAdvance($run);
        expect($row->fresh()->state)->toBe('completed');
        Http::assertSentCount($calls + 1);
    } else {
        expect($row->state)->toBe('uncertain');
        tailDue($run);
        if ($phase === 'P5') {
            app(ScientificProcessing::class)->recover();
            tailAdvance($run);
            expect($row->fresh()->state)->toBe('uncertain')
                ->and(RunStage::query()->where('run_id', $run->id)->where('stage', 'P6')->firstOrFail()->state)->toBe('completed');
            Http::assertSentCount($calls + 1);
        } else {
            expect(app(ScientificProcessing::class)->recover())->toBe(0);
            tailAdvance($run);
            Http::assertSentCount($calls);
        }
        expect($run->fresh()->status)->not->toBe(AnalysisRunStatus::Completed);
    }
})->with(['P5', 'P6'])->with(['prepared', 'sending']);

test('tail cumulative budget exhaustion is explicit and preserves the confirmed prefix', function (string $budget) {
    $run = tailPrefix();
    $processing = RunScientificProcessing::query()->findOrFail($run->id);
    $snapshot = $processing->snapshot;
    $column = $budget === 'input_bytes' ? 'input_bytes' : 'output_tokens_reserved';
    $ceiling = $budget === 'input_bytes' ? $snapshot['limits']['input_bytes'] : $snapshot['limits']['output_tokens'];
    DB::table('run_scientific_processing')->where('run_id', $run->id)->update([$column => $ceiling]);
    $p4 = app(ScientificResults::class)->get($run->project->user, $run, 'P4');
    tailAdvance($run, 2);
    expect($run->fresh()->status)->toBe(AnalysisRunStatus::Failed)
        ->and(app(ScientificResults::class)->get($run->project->user, $run, 'P4'))->toBe($p4)
        ->and($processing->fresh()->getAttribute($column))->toBe($ceiling);
    Http::assertSentCount(13);
})->with(['input_bytes', 'output_tokens']);

test('P6 retains partial invalid reference claims privately without successful closure', function () {
    $run = tailPrefix();
    tailAdvance($run);
    ScientificFixtures::fake($run, function ($request) {
        if (($request['system_instruction'] ?? null) !== P6Prompt::INSTRUCTION) {
            return null;
        }
        $rows = P6Fixtures::model(json_decode($request['input'], true, 512, JSON_THROW_ON_ERROR));
        $rows[0]['candidate_evidence_refs'] = ['unknown-evidence'];

        return Http::response(P1Fixtures::envelope($rows));
    });
    tailAdvance($run);
    $p6 = app(ScientificResults::class)->get($run->project->user, $run, 'P6');
    expect($p6['technical_valid'])->toBeFalse()->and($p6['error'])->toBe('invalid_candidate_references')
        ->and($p6['claims'])->not->toBeEmpty()->and($p6['claims'][0]['reference_errors'])->not->toBeEmpty()
        ->and($run->fresh()->status)->toBe(AnalysisRunStatus::Failed);
});

test('archived P5 P6 prompts schemas and model survive durable recovery without replacement', function () {
    [$run] = ScientificFixtures::ready();
    app(RequestScientificProcessing::class)->handle($run->project->user, $run, 'gemini-4-hydrogen');
    $processing = RunScientificProcessing::query()->findOrFail($run->id);
    $snapshot = $processing->snapshot;
    foreach (['P5', 'P6'] as $phase) {
        $snapshot['prompts'][$phase]['instruction'] .= ' Archived testing variant.';
        $snapshot['prompts'][$phase]['version'] = 'archived-'.strtolower($phase).'-v1';
        $snapshot['prompts'][$phase]['content_hash'] = hash('sha256', json_encode([
            $snapshot['prompts'][$phase]['instruction'], $snapshot['prompts'][$phase]['schema'],
        ], JSON_THROW_ON_ERROR));
    }
    $body = json_encode($snapshot, JSON_THROW_ON_ERROR);
    DB::table('run_scientific_processing')->where('run_id', $run->id)->update([
        'snapshot' => $body, 'fingerprint' => ScientificProfile::fingerprint($snapshot), 'persisted_bytes' => strlen($body),
    ]);
    ScientificFixtures::fake($run, function ($request) use ($snapshot) {
        foreach (['P5', 'P6'] as $phase) {
            if (($request['system_instruction'] ?? null) === $snapshot['prompts'][$phase]['instruction']) {
                $input = json_decode($request['input'], true, 512, JSON_THROW_ON_ERROR);
                $rows = $phase === 'P5' ? P5Fixtures::model($input) : P6Fixtures::model($input);

                return Http::response(P1Fixtures::envelope($rows));
            }
        }

        return null;
    });
    tailAdvance($run, 14);
    tailDue($run);
    expect(app(ScientificProcessing::class)->recover())->toBe(1);
    // Idempotent admission compares against its own archived snapshot, never today's defaults.
    expect(app(RequestScientificProcessing::class)->handle($run->project->user, $run, 'gemini-4-hydrogen')->snapshot)->toBe($snapshot);
    tailAdvance($run);
    foreach (['P5', 'P6'] as $phase) {
        $result = app(ScientificResults::class)->get($run->project->user, $run, $phase);
        expect($result['prompt'])->toBe($snapshot['prompts'][$phase])
            ->and($result['request']['system_instruction'])->toBe($snapshot['prompts'][$phase]['instruction'])
            ->and($result['request']['response_format']['schema'])->toBe($snapshot['prompts'][$phase]['schema'])
            ->and($result['request']['model'])->toBe($snapshot['model']);
    }
    expect($run->fresh()->status)->toBe(AnalysisRunStatus::Completed);
    Http::assertSentCount(15);
});

test('recovery of abandoned P5 sending schedules P6 once without repeating the uncertain request', function () {
    $run = tailPrefix();
    $armed = true;
    Event::listen(TransactionCommitted::class, function () use ($run, &$armed) {
        if ($armed && RunStage::query()->where('run_id', $run->id)->where('stage', 'P5')->where('state', 'sending')->exists()) {
            $armed = false;
            DB::table('run_scientific_processing')->where('run_id', $run->id)->increment('generation');
            throw new RuntimeException('Synthetic lost worker.');
        }
    });
    tailAdvance($run);
    Http::assertSentCount(13);
    DB::table('run_scientific_processing')->where('run_id', $run->id)->update([
        'lease_expires_at' => now()->subSecond()->format('Y-m-d H:i:s.uP'),
    ]);
    expect(app(ScientificProcessing::class)->recover())->toBe(1)->and(app(ScientificProcessing::class)->recover())->toBe(0);
    tailAdvance($run);
    $p5 = RunStage::query()->where('run_id', $run->id)->where('stage', 'P5')->firstOrFail();
    expect($p5->state)->toBe('uncertain')->and($run->fresh()->status)->toBe(AnalysisRunStatus::Failed);
    $dependency = ['id' => $p5->id, 'sha256' => null, 'observation_sha256' => ScientificResults::observationHash($p5)];
    expect(fn () => ScientificResults::assertDependency($p5, $dependency))->toThrow(ScientificFailure::class, 'dependency_integrity');
    $p6 = app(ScientificResults::class)->get($run->project->user, $run, 'P6');
    expect($p6['technical_valid'])->toBeTrue()->and($p6['p5_result']['observation_only'])->toBeTrue();
    Http::assertSentCount(14);
});
