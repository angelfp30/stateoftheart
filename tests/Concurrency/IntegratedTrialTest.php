<?php

use App\Actions\RequestFileSearchPreparation;
use App\Actions\RequestScientificProcessing;
use App\Enums\AnalysisRunStatus;
use App\Jobs\AdvanceFileSearchPreparation;
use App\Jobs\AdvanceScientificProcessing;
use App\Models\RunScientificProcessing;
use App\Models\RunStage;
use App\Models\User;
use App\Services\Analysis\ScientificContext;
use App\Services\Analysis\ScientificFailure;
use App\Services\Analysis\ScientificProcessing;
use App\Services\Analysis\ScientificReceipt;
use App\Services\FileSearch\FileSearchAdmission;
use App\Services\FileSearch\FileSearchCoordinationException;
use App\Services\FileSearch\FileSearchDocumentClock;
use App\Services\FileSearch\FileSearchProviderLock;
use App\Services\FileSearch\FileSearchTrial;
use App\Services\FileSearch\FileSearchTrialAuthorization;
use App\Services\FileSearch\FileSearchTrialWorker;
use App\Services\FileSearch\LocalPreparationWork;
use App\Services\Products\ScientificProducts;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\AnalysisRunFixtures;
use Tests\Support\FileSearchTrialFakeProvider;
use Tests\Support\ScientificFixtures;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(DatabaseMigrations::class);

require_once __DIR__.'/../Support/integrated_trial_fixtures.php';

beforeEach(fn () => integratedConfigure());

afterEach(function () {
    Date::setTestNow(null);
});

test('one signed integrated five document trial completes preparation A P1 P6 products cleanup and B using fake HTTP', function () {
    [$run, $authorization] = integratedInput();
    app(FileSearchTrialWorker::class)->within($authorization, 'synthetic-operator', function () use ($run) {
        integratedPrepare($run);
        $a = Storage::disk('local')->get('private/file-search-trials/'.$run->id.'/cut-A.json');
        $initial = RunScientificProcessing::findOrFail($run->id);
        expect($initial->status)->toBe('waiting')->and($initial->snapshot['authorization_ref'])->toBe(app(FileSearchTrial::class)->authorizationHash());
        $profile = app(FileSearchTrial::class)->scientificProfile();
        expect(app(RequestScientificProcessing::class)->handle($run->project->user, $run, $profile['model'], $profile)->fingerprint)->toBe($initial->fingerprint);
        expect(config('queue.connections.database.retry_after'))->toBe(90);
        expect(app(FileSearchTrialWorker::class)->daemonArguments($run->id, true)['--timeout'])->toBe(150);
        for ($i = 0; $i < 15; $i++) {
            integratedAdvance($run);
        }
        expect($run->fresh()->status)->toBe(AnalysisRunStatus::Completed);
        $processing = $initial->fresh();
        expect($processing->requests_reserved)->toBe(15);
        $stages = RunStage::where('run_id', $run->id)->get();
        expect($stages->every(fn ($stage) => $stage->state === 'completed'))->toBeTrue();
        $receipt = app(ScientificReceipt::class)->read($processing, $stages->first());
        expect($receipt['provider']['input_volume']['tpm_guaranteed'])->toBeFalse();
        $products = app(ScientificProducts::class);
        $manifest = $products->generate($run->project->user, $run);
        foreach (array_keys($manifest['files']) as $name) {
            expect($products->read($run->project->user, $run, $name))->not->toBeEmpty();
        }
        expect($products->read($run->project->user, $run, 'reports.json'))->toContain('provider_contract_http_fake');
        Http::assertSentCount(15); // ScientificFixtures resets the HTTP recording after preparation (18).
        app(FileSearchTrial::class)->stopScience($run->id);
        expect(app(FileSearchTrial::class)->inspect($run->id))->toBe('cleanup_only');
        $provider = new FileSearchTrialFakeProvider($run->id);
        Http::fake(['https://generativelanguage.googleapis.com/*' => $provider(...)]);
        for ($i = 0; $i < 19; $i++) {
            integratedDue($run);
            app(FileSearchAdmission::class)->cleanup($run->project->user, $run->id, $i !== 0, true);
        }
        $b = json_decode(Storage::disk('local')->get('private/file-search-trials/'.$run->id.'/cut-B.json'), true);
        expect($b['evidence']['phase'])->toBe('revoked')->and($b['evidence']['cleanup_status'])->toBe('completed');
        expect($b['evidence']['scientific']['status'])->toBe('completed');
        expect(array_filter($b['evidence']['used'], fn ($v) => $v === 'preparation'))->toHaveCount(18);
        expect(array_filter($b['evidence']['used'], 'is_array'))->toHaveCount(15);
        expect(array_filter($b['evidence']['used'], fn ($v) => $v === 'cleanup'))->toHaveCount(19);
        expect(Storage::disk('local')->get('private/file-search-trials/'.$run->id.'/cut-A.json'))->toBe($a);
        $products->read($run->project->user, $run, 'state-of-the-art.docx');
        $directory = storage_path('app/private/integrated-trial-validation');
        if (! is_dir($directory)) {
            mkdir($directory, 0700, true);
        }
        file_put_contents($directory.'/five-summary.json', json_encode(['transport' => 'http_fake', 'simulation_only' => true,
            'documentary_requests' => 18, 'scientific_requests' => $processing->requests_reserved, 'cleanup_requests' => 19,
            'cut_a_verified' => true, 'cut_b_verified' => true, 'products' => array_keys($manifest['files']),
            'scientifically_approved' => false, 'persisted_logical_bytes' => $processing->persisted_bytes], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    });
});

test('integrated contract rejects wrong signed bindings', function (string $field) {
    [$run, $authorization] = integratedInput(function (&$m) use ($field) {
        match ($field) {
            'owner' => $m['owner_id']++, 'run' => $m['run_id']++, 'project' => $m['project_id']++,
            'corpus' => $m['documents'][0]['sha256_snapshot'] = str_repeat('a', 64),
            'order' => $m['documents'] = array_reverse($m['documents']),
            'operator' => $m['operator'] = 'wrong-operator',
            'model' => $m['scientific_profile']['model'] = 'unapproved-model',
            'reserve' => $m['budgets']['cleanup'] = 39,
            'margin' => $m['windows']['cleanup'] = 3600,
            'phase' => $m['operations'][] = 'arbitrary',
        };
    });
    expect(fn () => app(FileSearchTrialWorker::class)->within($authorization, 'synthetic-operator', fn () => null))->toThrow(FileSearchCoordinationException::class);
    Http::assertNothingSent();
})->with(['owner', 'run', 'project', 'corpus', 'order', 'operator', 'model', 'reserve', 'margin', 'phase']);

test('real loaders and operative commands remain closed even with flags enabled', function () {
    config(['file_search.allow_real' => true, 'gemini.allow_real' => true]);
    expect(FileSearchTrialAuthorization::operationallyApproved())->toBeTrue();
    expect(fn () => FileSearchTrialAuthorization::loadReal())->toThrow(FileSearchCoordinationException::class);
    foreach (['prepare', 'science-work', 'science-recover', 'cleanup'] as $action) {
        $this->artisan('file-search:trial-work', ['--action' => $action, '--operator' => 'synthetic-operator'])->assertExitCode(1);
    }
    Http::assertNothingSent();
});

test('science requires C6 and verified cut A and keeps the same admission', function () {
    [$run, $authorization] = integratedInput();
    app(FileSearchTrialWorker::class)->within($authorization, 'synthetic-operator', function () use ($run) {
        app(RequestFileSearchPreparation::class)->handle($run->project->user, $run);
        $profile = app(FileSearchTrial::class)->scientificProfile();
        expect(fn () => ScientificContext::post('F2.4', ['model' => $profile['model']]))
            ->toThrow(ScientificFailure::class, 'scientific_claim_required');
        $one = app(RequestScientificProcessing::class)->handle($run->project->user, $run, $profile['model'], $profile);
        $two = app(RequestScientificProcessing::class)->handle($run->project->user, $run, $profile['model'], $profile);
        expect($two->fingerprint)->toBe($one->fingerprint)->and(RunStage::where('run_id', $run->id)->count())->toBe(15);
        expect(fn () => app(FileSearchTrial::class)->enterScience($run->id))->toThrow(FileSearchCoordinationException::class);
        app(ScientificProcessing::class)->wake($run->id);
        expect(app(FileSearchTrial::class)->inspect($run->id))->toBe('preparation');
        $wrong = $profile;
        foreach (['provider_project_key' => 'projects/999999999999', 'input_fingerprint' => str_repeat('a', 64)] as $field => $bad) {
            expect(fn () => app(FileSearchTrial::class)->assertScience([...$profile, $field => $bad]))->toThrow(FileSearchCoordinationException::class);
        }
        $wrong['generation']['thinking_level'] = 'high';
        expect(fn () => app(RequestScientificProcessing::class)->handle($run->project->user, $run, $wrong['model'], $wrong))->toThrow(FileSearchCoordinationException::class);
        Http::assertNothingSent();
    });
});

test('early native delivery is delayed and an uncertain operation is never resent before safe stop and cleanup', function () {
    [$run, $authorization] = integratedInput();
    app(FileSearchTrialWorker::class)->within($authorization, 'synthetic-operator', function () use ($run) {
        integratedPrepare($run);
        $processing = RunScientificProcessing::findOrFail($run->id);
        $job = new AdvanceScientificProcessing($run->id, $processing->generation);
        $before = RunStage::where('run_id', $run->id)->where('state', 'pending')->count();
        $job->handle(app(ScientificProcessing::class)); // Last documentary response requires another 20 seconds.
        Http::assertNothingSent();
        expect(RunStage::where('run_id', $run->id)->where('state', 'pending')->count())->toBe($before);
        Bus::assertDispatched(AdvanceScientificProcessing::class, fn ($j) => $j->delay !== null && $j->connection === 'scientific_trial');
        $job->timeout = 60;
        expect(fn () => $job->handle(app(ScientificProcessing::class)))->toThrow(FileSearchCoordinationException::class);
        $lock = app(FileSearchProviderLock::class)->acquire('projects/123456789012');
        try {
            expect(fn () => app(FileSearchTrial::class)->stopScience($run->id))->toThrow(FileSearchCoordinationException::class, 'provider_busy');
        } finally {
            $lock->release();
        }
        $attempts = 0;
        ScientificFixtures::fake($run->fresh(), function () use (&$attempts) {
            $attempts++;
            throw new ConnectionException('synthetic outcome unknown');
        }, true);
        integratedAdvance($run);
        $first = RunStage::where('run_id', $run->id)->orderBy('position')->firstOrFail();
        expect($first->state)->toBe('uncertain')->and($processing->fresh()->requests_reserved)->toBe(1);
        $used = app(FileSearchTrial::class)->evidence($run->id)['used'];
        expect(array_filter($used, 'is_array'))->toHaveCount(1);
        expect(app(ScientificProcessing::class)->recover(1))->toBe(0);
        integratedAdvance($run);
        expect($attempts)->toBe(1);
        app(FileSearchTrial::class)->stopScience($run->id);
        expect($first->fresh()->state)->toBe('uncertain')->and($processing->fresh()->status)->toBe('cancelled');
        $provider = new FileSearchTrialFakeProvider($run->id);
        Http::fake(['https://generativelanguage.googleapis.com/*' => $provider(...)]);
        integratedDue($run);
        expect(app(FileSearchAdmission::class)->cleanup($run->project->user, $run->id, false, true))->toBe('advanced');
        expect(array_intersect_key(app(FileSearchTrial::class)->evidence($run->id)['used'], $used))->toBe($used);
    });
});

test('signed revocation during HTTP retains a private ineligible receipt and denies cleanup', function () {
    [$run, $authorization] = integratedInput();
    app(FileSearchTrialWorker::class)->within($authorization, 'synthetic-operator', function () use ($run) {
        integratedPrepare($run);
        ScientificFixtures::fake($run->fresh(), function () use ($run) {
            app(FileSearchTrial::class)->revoke($run->id);

            return null;
        }, true);
        integratedAdvance($run);
        $processing = RunScientificProcessing::findOrFail($run->id);
        $first = RunStage::where('run_id', $run->id)->orderBy('position')->firstOrFail();
        expect($first->state)->toBe('uncertain')->and($first->result_body)->toBeNull();
        $receipt = app(ScientificReceipt::class)->read($processing, $first);
        expect($receipt['publication_eligible'])->toBeFalse();
        expect(fn () => app(FileSearchAdmission::class)->cleanup($run->project->user, $run->id, false, true))->toThrow(FileSearchCoordinationException::class, 'trial_revoked');
        Http::assertSentCount(1);
    });
});

test('science and total expiry preserve their frozen limits without granting cleanup on an expired permit', function (bool $global) {
    [$run, $authorization, , $manifest] = integratedInput();
    app(FileSearchTrialWorker::class)->within($authorization, 'synthetic-operator', function () use ($run, $manifest, $global) {
        integratedPrepare($run);
        $clock = app(FileSearchDocumentClock::class);
        $target = CarbonImmutable::parse($manifest['expires_at'])->subSeconds($global ? -1 : 4200 + 149);
        $clock->elapsed = $clock->base->diffInSeconds($target, false);
        $clock->now();
        expect(fn () => integratedAdvance($run))->toThrow(FileSearchCoordinationException::class);
        if ($global) {
            expect(fn () => app(FileSearchAdmission::class)->cleanup($run->project->user, $run->id, false, true))->toThrow(FileSearchCoordinationException::class, 'trial_expired_needs_review');
        } else {
            app(FileSearchTrial::class)->stopScience($run->id);
            expect(app(FileSearchTrial::class)->inspect($run->id))->toBe('cleanup_only');
        }
        expect(RunScientificProcessing::findOrFail($run->id)->requests_reserved)->toBe(0);
        Http::assertNothingSent();
    });
})->with([false, true]);

test('native scientific database dispatch and durable receipt recovery use one send and the same signed budget', function () {
    [$run, $authorization] = integratedInput();
    app(FileSearchTrialWorker::class)->within($authorization, 'synthetic-operator', function () use ($run) {
        integratedPrepare($run);
        integratedDue($run);
        $processing = RunScientificProcessing::findOrFail($run->id);
        $stage = RunStage::where('run_id', $run->id)->orderBy('position')->firstOrFail();
        $path = 'private/scientific-receipts/'.$run->id.'/'.$processing->fingerprint.'/'.$stage->id.'.enc';
        $block = true;
        DB::connection()->beforeStartingTransaction(function () use (&$block, $path) {
            if ($block && Storage::disk('local')->exists($path)) {
                throw new RuntimeException('synthetic DB outage after fsync');
            }
        });
        expect(fn () => integratedAdvance($run))->toThrow(RuntimeException::class, 'synthetic DB outage after fsync');
        $block = false;
        expect($stage->fresh()->state)->toBe('sending');
        $clock = app(FileSearchDocumentClock::class);
        $clock->elapsed += 181;
        $clock->now();
        expect(app(ScientificProcessing::class)->recover(1))->toBe(1);
        expect($stage->fresh()->state)->toBe('response_recorded');
        $processing->refresh();
        $job = new AdvanceScientificProcessing($run->id, $processing->generation);
        $job->delay(null);
        app('queue')->connection('scientific_trial')->push($job, '', 'scientific-trial-'.$run->id);
        $native = app('queue')->connection('scientific_trial')->pop('scientific-trial-'.$run->id);
        expect($native)->not->toBeNull();
        Bus::swap(Bus::getFacadeRoot()->dispatcher);
        $native->fire();
        expect($native->isDeleted())->toBeTrue()->and($stage->fresh()->state)->toBe('completed');
        expect($processing->fresh()->requests_reserved)->toBe(1);
        expect(array_filter(app(FileSearchTrial::class)->evidence($run->id)['used'], 'is_array'))->toHaveCount(1);
        Http::assertSentCount(1);
    });
});

test('integrated reload keeps nonrenewable buckets and denies a sixteenth scientific reservation without borrowing cleanup', function () {
    [$run, $authorization, $prefix] = integratedInput();
    app(FileSearchTrialWorker::class)->within($authorization, 'synthetic-operator', function () use ($run, $authorization) {
        integratedPrepare($run);
        $authorization->state(function (&$state) {
            for ($i = 2000; $i < 2015; $i++) {
                $state['used']['science:'.$i] = ['request_sha256' => str_repeat('a', 64), 'generation' => 1,
                    'lease_token' => (string) Str::uuid(), 'operator' => 'synthetic-operator'];
            }
        });
        integratedAdvance($run);
        Http::assertNothingSent();
        expect(array_filter(app(FileSearchTrial::class)->evidence($run->id)['used'], 'is_array'))->toHaveCount(15);
        app(FileSearchTrial::class)->stopScience($run->id);
    });
    app(FileSearchTrialWorker::class)->within($authorization, 'synthetic-operator', function () use ($run) {
        $evidence = app(FileSearchTrial::class)->evidence($run->id);
        expect($evidence['phase'])->toBe('cleanup_only')->and(array_filter($evidence['used'], 'is_array'))->toHaveCount(15);
        expect(array_filter($evidence['used'], fn ($v) => $v === 'cleanup'))->toBe([]);
        expect(fn () => app(FileSearchTrial::class)->scientificProfile() && app(FileSearchTrial::class)->enterScience($run->id))->toThrow(FileSearchCoordinationException::class);
    });
});

test('normal operational input creation remains owned idempotent and has no network or scientific admission', function () {
    $project = AnalysisRunFixtures::project();
    $arguments = ['project' => $project->id, '--owner' => $project->user_id,
        '--document' => AnalysisRunFixtures::ids($project), '--key' => (string) Str::uuid()];
    $this->artisan('file-search:trial-input', $arguments)->assertExitCode(0);
    $this->artisan('file-search:trial-input', $arguments)->assertExitCode(0);
    expect($project->analysisRuns()->count())->toBe(1)->and(RunScientificProcessing::count())->toBe(0);
    $arguments['--owner'] = User::factory()->create()->id;
    $this->artisan('file-search:trial-input', $arguments)->assertExitCode(1);
    Http::assertNothingSent();
});

test('quota Retry After is a durable temporal restriction and never authorizes another send', function (bool $date) {
    [$run, $authorization] = integratedInput();
    app(FileSearchTrialWorker::class)->within($authorization, 'synthetic-operator', function () use ($run, $date) {
        integratedPrepare($run);
        integratedDue($run);
        $retry = $date ? now()->utc()->addSeconds(300)->format(DATE_RFC7231) : '300';
        ScientificFixtures::fake($run->fresh(), fn () => Http::response(['error' => ['status' => 'RESOURCE_EXHAUSTED']], 429, ['Retry-After' => $retry]), true);
        integratedAdvance($run);
        $processing = RunScientificProcessing::findOrFail($run->id);
        expect($processing->status)->toBe('failed')->and($processing->requests_reserved)->toBe(1);
        expect(app(FileSearchTrial::class)->scientificDue($run->id)->diffInSeconds(now(), true))->toBeGreaterThan(298);
        $stage = RunStage::where('run_id', $run->id)->orderBy('position')->firstOrFail();
        expect(app(ScientificReceipt::class)->read($processing, $stage)['provider']['quota_limited'])->toBeTrue();
        expect(app(ScientificProcessing::class)->recover(1))->toBe(0);
        Http::assertSentCount(1);
        app(FileSearchTrial::class)->stopScience($run->id);
    });
})->with([false, true]);

test('local input cap stops before HTTP and schema retains historical null and rejects malformed authorization identities', function () {
    [$run, $authorization] = integratedInput(function (&$m) {
        $m['local_input']['bytes_per_request'] = 1;
    });
    app(FileSearchTrialWorker::class)->within($authorization, 'synthetic-operator', function () use ($run) {
        integratedPrepare($run);
        $processing = RunScientificProcessing::findOrFail($run->id);
        $profile = $processing->snapshot;
        foreach (['', 123, str_repeat('a', 63), str_repeat('z', 64)] as $bad) {
            $changed = [...$profile, 'authorization_ref' => $bad];
            expect(fn () => DB::transaction(fn () => DB::table('run_scientific_processing')->where('run_id', $run->id)
                ->update(['snapshot' => json_encode($changed)])))->toThrow(QueryException::class);
        }
        DB::transaction(fn () => DB::table('run_scientific_processing')->where('run_id', $run->id)->update(['snapshot' => json_encode([...$profile, 'authorization_ref' => null])]));
        DB::table('run_scientific_processing')->where('run_id', $run->id)->update(['snapshot' => json_encode($profile)]);
        $migration = require database_path('migrations/2026_11_29_000001_bind_scientific_trial_authorization.php');
        expect(fn () => $migration->down())->toThrow(RuntimeException::class);
        integratedAdvance($run);
        Http::assertNothingSent();
        expect(array_filter(app(FileSearchTrial::class)->evidence($run->id)['used'], 'is_array'))->toBe([]);
        expect(RunStage::where('run_id', $run->id)->orderBy('position')->firstOrFail()->state)->toBe('uncertain');
    });
});

test('native queue exhaustion preserves sending generation and recovery fences with or without a receipt', function (bool $receipt) {
    [$run, $authorization] = integratedInput();
    app(FileSearchTrialWorker::class)->within($authorization, 'synthetic-operator', function () use ($run, $receipt) {
        integratedPrepare($run);
        integratedDue($run);
        $processing = RunScientificProcessing::findOrFail($run->id);
        $generation = $processing->generation;
        $stage = RunStage::where('run_id', $run->id)->orderBy('position')->firstOrFail();
        $blocked = false;
        $transports = 0;
        $path = 'private/scientific-receipts/'.$run->id.'/'.$processing->fingerprint.'/'.$stage->id.'.enc';
        DB::connection()->beforeStartingTransaction(function () use (&$blocked, $receipt, $path): void {
            if ($blocked && (! $receipt || Storage::disk('local')->exists($path))) {
                throw new RuntimeException('synthetic loss before outcome transaction');
            }
        });
        ScientificFixtures::fake($run->fresh(), function () use (&$blocked, &$transports, $receipt) {
            $transports++;
            $blocked = true;
            if (! $receipt) {
                throw new ConnectionException('synthetic missing response');
            }

            return null;
        }, true);
        $queue = app('queue')->connection('scientific_trial');
        $queueName = 'scientific-trial-'.$run->id;
        $queue->push((new AdvanceScientificProcessing($run->id, $generation))->delay(null), '', $queueName);
        $first = $queue->pop($queueName);
        expect($first->attempts())->toBe(1);
        Bus::swap(Bus::getFacadeRoot()->dispatcher);
        expect(fn () => $first->fire())->toThrow(RuntimeException::class, 'synthetic loss before outcome transaction');
        $blocked = false;
        expect($stage->fresh()->state)->toBe('sending');
        expect($processing->fresh()->generation)->toBe($generation)
            ->and($processing->fresh()->requests_reserved)->toBe(1);
        expect(app(ScientificReceipt::class)->read($processing->fresh(), $stage->fresh()) !== null)->toBe($receipt);
        // Portable queue/recovery regression only: accelerated fixture time is not Linux timing evidence.
        $clock = app(FileSearchDocumentClock::class);
        $clock->elapsed += 211;
        $clock->now();
        $second = $queue->pop($queueName);
        expect($second->getJobId())->toBe($first->getJobId())->and($second->attempts())->toBe(2);
        expect(fn () => app('queue.worker')->process('scientific_trial', $second,
            new WorkerOptions(maxTries: 1, timeout: 150)))
            ->toThrow(MaxAttemptsExceededException::class);
        expect($stage->fresh()->state)->toBe('sending')
            ->and($processing->fresh()->generation)->toBe($generation);
        expect($transports)->toBe(1);
        $recovered = app(ScientificProcessing::class)->recover(1);
        expect($recovered)->toBe($receipt ? 1 : 0);
        expect($stage->fresh()->state)->toBe($receipt ? 'response_recorded' : 'uncertain');
        expect($processing->fresh()->generation)->toBe($generation + ($receipt ? 1 : 0))
            ->and($processing->fresh()->requests_reserved)->toBe(1)
            ->and($processing->fresh()->lease_token)->toBeNull();
        (new AdvanceScientificProcessing($run->id, $generation))->handle(app(ScientificProcessing::class));
        expect($stage->fresh()->state)->toBe($receipt ? 'response_recorded' : 'uncertain');
        if ($receipt) {
            (new AdvanceScientificProcessing($run->id, $processing->fresh()->generation))->handle(app(ScientificProcessing::class));
            expect($stage->fresh()->state)->toBe('completed');
        } else {
            expect(app(ScientificProcessing::class)->recover(1))->toBe(0);
            expect($stage->fresh()->error_code)->toBe('transport_outcome_unknown');
            expect($processing->fresh()->status)->toBe('interrupted')
                ->and($processing->fresh()->next_action_at)->toBeNull()
                ->and($processing->fresh()->generation)->toBe($generation);
            expect(DB::table('jobs')->where('queue', $queueName)->count())->toBe(0);
        }
        expect($transports)->toBe(1)->and($processing->fresh()->requests_reserved)->toBe(1);
        expect(array_filter(app(FileSearchTrial::class)->evidence($run->id)['used'], 'is_array'))->toHaveCount(1);
    });
})->with([false, true]);

test('seven document signed integrated corpus with provisional uploads reaches C6 then exact cleanup without finalize replay', function () {
    [$run, $authorization] = integratedInput(documentCount: 7);
    app(FileSearchTrialWorker::class)->within($authorization, 'synthetic-operator', function () use ($run) {
        $p = app(RequestFileSearchPreparation::class)->handle($run->project->user, $run);
        $profile = app(FileSearchTrial::class)->scientificProfile();
        app(RequestScientificProcessing::class)->handle($run->project->user, $run, $profile['model'], $profile);
        $provider = new FileSearchTrialFakeProvider($run->id, provisionalUploads: true);
        Http::fake(['https://generativelanguage.googleapis.com/*' => $provider(...)]);
        for ($i = 0; $i < 38 && $p->fresh()->preparation_status->value !== 'ready'; $i++) {
            integratedDue($run);
            (new AdvanceFileSearchPreparation($run->id))->handle(app(LocalPreparationWork::class));
        }
        expect($p->fresh()->preparation_status->value)->toBe('ready')->and($p->documents()->where('status', 'active')->count())->toBe(7);
        $a = Storage::disk('local')->get('private/file-search-trials/'.$run->id.'/cut-A.json');
        expect(json_decode($a, true)['evidence']['bindings'])->toHaveCount(7);
        $operations = $p->operations();
        expect((clone $operations)->where('kind', 'finish_upload')->where('state', 'dispatched')->count())->toBe(7)
            ->and((clone $operations)->where('kind', 'get_operation')->where('state', 'dispatched')->count())->toBe(21)
            ->and((clone $operations)->where('kind', 'get_document')->where('state', 'dispatched')->count())->toBe(7);
        expect(array_filter(app(FileSearchTrial::class)->evidence($run->id)['used'], fn ($v) => $v === 'preparation'))->toHaveCount(45);
        app(FileSearchTrial::class)->stopScience($run->id);
        for ($i = 0; $i < 25; $i++) {
            integratedDue($run);
            app(FileSearchAdmission::class)->cleanup($run->project->user, $run->id, $i !== 0, true);
        }
        $b = json_decode(Storage::disk('local')->get('private/file-search-trials/'.$run->id.'/cut-B.json'), true);
        expect($b['evidence']['phase'])->toBe('revoked')->and($b['evidence']['cleanup_status'])->toBe('completed')
            ->and($b['evidence']['previous_sha256'])->toBe(json_decode($a, true)['sha256']);
        expect(array_filter($b['evidence']['used'], fn ($v) => $v === 'cleanup'))->toHaveCount(25);
        expect(Storage::disk('local')->get('private/file-search-trials/'.$run->id.'/cut-A.json'))->toBe($a);
        Http::assertSentCount(70);
    });
});

test('signed seven document failed science with one consumed reservation closes normally with original A and B without products', function () {
    [$run, $authorization] = integratedInput(documentCount: 7);
    app(FileSearchTrialWorker::class)->within($authorization, 'synthetic-operator', function () use ($run) {
        $p = app(RequestFileSearchPreparation::class)->handle($run->project->user, $run);
        $profile = app(FileSearchTrial::class)->scientificProfile();
        app(RequestScientificProcessing::class)->handle($run->project->user, $run, $profile['model'], $profile);
        $provider = new FileSearchTrialFakeProvider($run->id);
        Http::fake(['https://generativelanguage.googleapis.com/*' => $provider(...)]);
        for ($i = 0; $i < 17; $i++) {
            integratedDue($run);
            (new AdvanceFileSearchPreparation($run->id))->handle(app(LocalPreparationWork::class));
        }
        expect($p->fresh()->preparation_status->value)->toBe('ready')
            ->and($p->documents()->where('status', 'active')->where('provider_state', 'STATE_ACTIVE')->count())->toBe(7);
        $aPath = 'private/file-search-trials/'.$run->id.'/cut-A.json';
        $a = Storage::disk('local')->get($aPath);
        ScientificFixtures::fake($run, fn () => Http::response('{"secret":"SYNTHETIC-ONLY"}', 200), providerContract: true);
        integratedAdvance($run);
        $processing = RunScientificProcessing::findOrFail($run->id);
        expect($processing->status)->toBe('failed')->and($processing->requests_reserved)->toBe(1)
            ->and($processing->output_tokens_reserved)->toBe(2048)->and($processing->lease_token)->toBeNull();
        $remaining = RunStage::query()->where('run_id', $run->id)->where('state', 'pending')->get();
        expect($remaining)->toHaveCount(18)->and($remaining->every(fn ($stage) => $stage->deliveries === 0))->toBeTrue();
        $snapshot = $processing->snapshot;
        $generation = $processing->generation;
        app(FileSearchTrial::class)->stopScience($run->id);
        $provider = new FileSearchTrialFakeProvider($run->id);
        Http::fake(['https://generativelanguage.googleapis.com/*' => $provider(...)]);
        for ($i = 0; $i < 25; $i++) {
            integratedDue($run);
            app(FileSearchAdmission::class)->cleanup($run->project->user, $run->id, $i !== 0, true);
        }
        $b = json_decode(Storage::disk('local')->get('private/file-search-trials/'.$run->id.'/cut-B.json'), true);
        expect($b['evidence']['phase'])->toBe('revoked')->and($b['evidence']['cleanup_status'])->toBe('completed')
            ->and($b['evidence']['scientific']['status'])->toBe('failed')
            ->and($b['evidence']['scientific']['requests_reserved'])->toBe(1)
            ->and($b['evidence']['scientific']['scientifically_approved'])->toBeFalse()
            ->and($b['evidence']['previous_sha256'])->toBe(json_decode($a, true)['sha256'])
            ->and(Storage::disk('local')->get($aPath))->toBe($a)
            ->and(Storage::disk('scientific_products')->allFiles())->toBe([])
            ->and($run->fresh()->status)->toBe(AnalysisRunStatus::Failed)
            ->and($processing->fresh()->snapshot)->toBe($snapshot)->and($processing->fresh()->generation)->toBe($generation)
            ->and($processing->fresh()->requests_reserved)->toBe(1);
        expect(array_filter($b['evidence']['used'], 'is_array'))->toHaveCount(1);
        expect(array_filter($b['evidence']['used'], fn ($value) => $value === 'cleanup'))->toHaveCount(25);
    });
});
