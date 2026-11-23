<?php

use App\Actions\CreateAnalysisRun;
use App\Actions\RecoverFileSearchDispatches;
use App\Actions\RequestFileSearchPreparation;
use App\Actions\TransitionAnalysisRun;
use App\Enums\AnalysisRunStatus;
use App\Exceptions\DocumentOperationFailed;
use App\Exceptions\ProjectFilesBusy;
use App\Jobs\AdvanceFileSearchPreparation;
use App\Models\AnalysisRun;
use App\Models\Document;
use App\Models\FileSearchOperation;
use App\Models\FileSearchProviderControl;
use App\Models\RunFileSearch;
use App\Models\RunFileSearchDocument;
use App\Models\User;
use App\Services\Analysis\AnalysisConfiguration;
use App\Services\Documents\DocumentFiles;
use App\Services\FileSearch\LocalPreparationWork;
use App\Services\FileSearch\OperationalPolicy;
use App\Support\TestingDatabaseGuard;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;
use Tests\Support\AnalysisRunFixtures;
use Tests\Support\FileSearchFixtures;
use Tests\Support\FileSearchOperationalFixtures;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(DatabaseMigrations::class);

beforeEach(function () {
    TestingDatabaseGuard::assertSafe(app());
    Storage::fake('documents', ['throw' => true]);
    $this->realBus = Bus::getFacadeRoot();
    Bus::fake();
    config(['file_search.provider_project_key' => 'projects/123456789012', 'file_search.operational_policy' => FileSearchOperationalFixtures::policy()]);
});

afterEach(function () {
    Http::assertNothingSent();
});

function c2Run(int $version = 2, bool $enabled = true): AnalysisRun
{
    $project = AnalysisRunFixtures::project();
    $configuration = AnalysisConfiguration::defaults($version);
    if ($version === 2) {
        $configuration['indexing_enabled'] = $enabled;
    }

    return app(CreateAnalysisRun::class)->handle($project->user, $project, AnalysisRunFixtures::ids($project), (string) Str::uuid(), $configuration);
}

function c2Request(AnalysisRun $run): RunFileSearch
{
    return app(RequestFileSearchPreparation::class)->handle($run->project->user, $run);
}

test('authorized request is durable idempotent and dispatches only after actual commit', function () {
    $run = c2Run();
    $listener = function () {
        expect(DB::transactionLevel())->toBeGreaterThan(0);
        Bus::assertNothingDispatched();
    };
    RunFileSearchDocument::created($listener);
    try {
        $preparation = c2Request($run);
    } finally {
        RunFileSearchDocument::flushEventListeners();
        RunFileSearchDocument::clearBootedModels();
    }
    $attributes = $preparation->fresh()->getRawOriginal();
    $associations = RunFileSearchDocument::all()->map->getRawOriginal()->all();
    expect(c2Request($run)->getRawOriginal())->toBe($attributes)
        ->and(RunFileSearch::count())->toBe(1)->and(RunFileSearchDocument::count())->toBe(5)
        ->and(RunFileSearchDocument::all()->map->getRawOriginal()->all())->toBe($associations)
        ->and(FileSearchOperation::count())->toBe(0)->and(FileSearchProviderControl::count())->toBe(1)
        ->and($run->fresh()->status)->toBe(AnalysisRunStatus::Queued)
        ->and(config('file_search.allow_real'))->toBeFalse();
    Bus::assertDispatchedTimes(AdvanceFileSearchPreparation::class, 1);
    Bus::assertDispatched(AdvanceFileSearchPreparation::class, fn ($job) => $job->runId === $run->id && $job->afterCommit === true);
});

test('owner is reloaded and foreign owner is hidden before file access', function () {
    $run = c2Run();
    $this->mock(DocumentFiles::class)->shouldNotReceive('verifiedStream');
    try {
        app(RequestFileSearchPreparation::class)->handle(User::factory()->create(), $run);
        $this->fail('Foreign request accepted.');
    } catch (AuthorizationException $exception) {
        expect($exception->status())->toBe(404);
    }
    expect(RunFileSearch::count())->toBe(0);
    Bus::assertNothingDispatched();
});

test('v1 disabled indexing terminal run and deleting project cannot request', function (string $case) {
    $run = c2Run($case === 'v1' ? 1 : 2, $case !== 'disabled');
    if ($case === 'terminal') {
        app(TransitionAnalysisRun::class)->handle($run->project->user, $run, AnalysisRunStatus::Queued, AnalysisRunStatus::Cancelled);
    }
    if ($case === 'deleting') {
        DB::table('projects')->where('id', $run->project_id)->update(['status' => 'deleting']);
    }
    expect(fn () => c2Request($run))->toThrow($case === 'disabled' ? LogicException::class : AuthorizationException::class);
    expect(RunFileSearch::count())->toBe(0);
    Bus::assertNothingDispatched();
})->with(['v1', 'disabled', 'terminal', 'deleting']);

test('default or incomplete operational configuration authorizes no internal request', function (string $case) {
    $run = c2Run();
    if ($case === 'identity') {
        config(['file_search.provider_project_key' => null]);
    } else {
        config(['file_search.operational_policy' => OperationalPolicy::defaults()]);
    }
    expect(fn () => c2Request($run))->toThrow(LogicException::class);
    expect(RunFileSearch::count())->toBe(0)->and(FileSearchProviderControl::count())->toBe(0);
    Bus::assertNothingDispatched();
})->with(['identity', 'capacity']);

test('invalid selection or original cannot persist preparation', function (string $case) {
    $run = c2Run();
    $selected = $run->runDocuments()->first();
    if ($case === 'snapshot') {
        DB::table('run_documents')->where('id', $selected->id)->update(['original_name_snapshot' => 'altered.pdf']);
    } elseif ($case === 'removed') {
        DB::table('run_documents')->where('id', $selected->id)->delete();
    } elseif ($case === 'missing') {
        Storage::disk('documents')->delete($selected->document->private_path);
    } elseif ($case === 'bytes') {
        Storage::disk('documents')->put($selected->document->private_path, 'altered');
    } else {
        $policy = FileSearchOperationalFixtures::policy();
        $policy['max_input_bytes'] = 1;
        config(['file_search.operational_policy' => $policy]);
    }
    expect(fn () => c2Request($run))->toThrow(in_array($case, ['missing', 'bytes']) ? DocumentOperationFailed::class : ValidationException::class);
    expect(RunFileSearch::count())->toBe(0)->and(RunFileSearchDocument::count())->toBe(0);
    Bus::assertNothingDispatched();
})->with(['snapshot', 'removed', 'missing', 'bytes', 'budget']);

test('originals are hashed outside transaction and database identity is checked again', function () {
    $run = c2Run();
    $files = new class extends DocumentFiles
    {
        public function verifiedStream(Document $document): mixed
        {
            expect(DB::transactionLevel())->toBe(0);
            $stream = parent::verifiedStream($document);
            DB::table('documents')->where('id', $document->id)->update(['original_name' => 'changed.pdf']);

            return $stream;
        }
    };
    app()->instance(DocumentFiles::class, $files);
    expect(fn () => c2Request($run))->toThrow(ValidationException::class);
    Bus::assertNothingDispatched();
});

test('association failure rolls back scope request associations and deferred dispatch', function () {
    $run = c2Run();
    RunFileSearchDocument::created(function () {
        throw new RuntimeException('synthetic rollback');
    });
    try {
        expect(fn () => c2Request($run))->toThrow(RuntimeException::class, 'synthetic rollback');
    } finally {
        RunFileSearchDocument::flushEventListeners();
        RunFileSearchDocument::clearBootedModels();
    }
    expect(RunFileSearch::count())->toBe(0)->and(RunFileSearchDocument::count())->toBe(0)
        ->and(FileSearchProviderControl::count())->toBe(0);
    Bus::assertNothingDispatched();
    c2Request($run);
    Bus::assertDispatchedTimes(AdvanceFileSearchPreparation::class, 1);
});

test('outer transactions are rejected before file IO', function () {
    $run = c2Run();
    DB::beginTransaction();
    try {
        expect(fn () => c2Request($run))->toThrow(LogicException::class, 'independent transaction');
    } finally {
        DB::rollBack();
    }
    Bus::assertNothingDispatched();
});

test('database queue receives no jobs on rollback and receives one only on commit', function () {
    $run = c2Run();
    Bus::swap($this->realBus);
    config(['queue.default' => 'database']);
    DB::beginTransaction();
    LocalPreparationWork::dispatch($run->id);
    expect(DB::table('jobs')->count())->toBe(0);
    DB::rollBack();
    expect(DB::table('jobs')->count())->toBe(0);
    DB::beginTransaction();
    LocalPreparationWork::dispatch($run->id);
    expect(DB::table('jobs')->count())->toBe(0);
    DB::commit();
    expect(DB::table('jobs')->count())->toBe(1);
});

test('postgresql locks serialize request and recovery across independent connections', function () {
    $run = c2Run();
    $settings = config('database.connections.pgsql');
    TestingDatabaseGuard::assertConfiguration('testing', 'pgsql', $settings, false);
    $connection = DB::build($settings);
    TestingDatabaseGuard::assertIdentity($connection->selectOne('select current_database() as name')->name);
    DB::statement("SET lock_timeout TO '200ms'");
    try {
        $connection->beginTransaction();
        $connection->table('projects')->where('id', $run->project_id)->lockForUpdate()->first();
        try {
            c2Request($run);
            $this->fail('Request bypassed project lock.');
        } catch (QueryException $exception) {
            expect($exception->getCode())->toBe('55P03');
        }
        $connection->rollBack();
        $preparation = c2Request($run);
        Bus::fake();
        $this->travel(301)->seconds();
        $connection->beginTransaction();
        $connection->table('run_file_search')->where('run_id', $run->id)->lockForUpdate()->first();
        try {
            app(RecoverFileSearchDispatches::class)->handle();
            $this->fail('Recovery bypassed preparation lock.');
        } catch (QueryException $exception) {
            expect($exception->getCode())->toBe('55P03');
        }
        $connection->rollBack();
        expect(app(RecoverFileSearchDispatches::class)->handle())->toBe(1)
            ->and(app(RecoverFileSearchDispatches::class)->handle())->toBe(0)
            ->and(c2Request($run)->correlation_key)->toBe($preparation->correlation_key);
        Bus::assertDispatchedTimes(AdvanceFileSearchPreparation::class, 1);
    } finally {
        if ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }
        $connection->disconnect();
        DB::statement('RESET lock_timeout');
    }
});

test('lost post commit dispatch remains recoverable with same identity and cooldown', function () {
    $run = c2Run();
    Bus::shouldReceive('dispatch')->once()->andThrow(new RuntimeException('synthetic queue unavailable'));
    expect(fn () => c2Request($run))->toThrow(RuntimeException::class, 'synthetic queue unavailable');
    $preparation = RunFileSearch::findOrFail($run->id);
    $identity = $preparation->only(['correlation_key', 'requested_at', 'requested_by_user_id', 'execution_policy_snapshot']);
    Bus::swap($this->realBus);
    Bus::fake();
    expect(app(RecoverFileSearchDispatches::class)->handle())->toBe(0);
    $this->travel(301)->seconds();
    expect(app(RecoverFileSearchDispatches::class)->handle())->toBe(1)
        ->and(app(RecoverFileSearchDispatches::class)->handle())->toBe(0)
        ->and($preparation->fresh()->only(array_keys($identity)))->toEqual($identity)
        ->and(RunFileSearch::count())->toBe(1)->and(RunFileSearchDocument::count())->toBe(5);
    Bus::assertDispatchedTimes(AdvanceFileSearchPreparation::class, 1);
    $job = new AdvanceFileSearchPreparation($run->id);
    $job->handle(app(LocalPreparationWork::class));
    $after = $preparation->fresh()->getRawOriginal();
    $job->handle(app(LocalPreparationWork::class));
    $this->travel(301)->seconds();
    expect($preparation->fresh()->getRawOriginal())->toBe($after)
        ->and($preparation->fresh()->getAttribute('next_action_at'))->toBeNull()
        ->and(app(RecoverFileSearchDispatches::class)->handle())->toBe(0)
        ->and(FileSearchOperation::count())->toBe(0);
});

test('recovery uses bounded batch and validates command limits', function () {
    c2Request(c2Run());
    c2Request(c2Run());
    Bus::fake();
    $this->travel(301)->seconds();
    expect(app(RecoverFileSearchDispatches::class)->handle(1))->toBe(1);
    Bus::assertDispatchedTimes(AdvanceFileSearchPreparation::class, 1);
    $this->artisan('file-search:recover-dispatches', ['--limit' => 1])->expectsOutput('Local jobs scheduled: 1')->assertSuccessful();
    $this->artisan('file-search:recover-dispatches', ['--limit' => 101])->assertExitCode(2);
    expect(fn () => app(RecoverFileSearchDispatches::class)->handle(0))->toThrow(InvalidArgumentException::class);
});

test('recovery and job respect revoked eligibility configuration and remote activity', function (string $case) {
    $run = c2Run();
    $preparation = c2Request($run);
    Bus::fake();
    if ($case === 'configuration') {
        config(['file_search.provider_project_key' => null]);
    } elseif ($case === 'owner') {
        DB::table('projects')->where('id', $run->project_id)->update(['user_id' => User::factory()->create()->id]);
    } elseif ($case === 'run') {
        app(TransitionAnalysisRun::class)->handle($run->project->user, $run, AnalysisRunStatus::Queued, AnalysisRunStatus::Cancelled);
    } elseif ($case === 'preparation') {
        $preparation->forceFill(['preparation_status' => 'preparing'])->save();
    } elseif ($case === 'association') {
        DB::table('run_file_search_documents')->where('run_id', $run->id)->update(['status' => 'uploading']);
    } else {
        FileSearchProviderControl::query()->first()->forceFill(['pause_code' => 'synthetic_pause'])->save();
    }
    $this->travel(301)->seconds();
    $attributes = $preparation->fresh()->getRawOriginal();
    expect(app(RecoverFileSearchDispatches::class)->handle())->toBe(0);
    (new AdvanceFileSearchPreparation($run->id))->handle(app(LocalPreparationWork::class));
    expect($preparation->fresh()->getRawOriginal())->toBe($attributes)->and(FileSearchOperation::count())->toBe(0);
    Bus::assertNothingDispatched();
})->with(['configuration', 'owner', 'run', 'preparation', 'association', 'pause']);

test('job serialization contains only local identity and framework queue options', function () {
    config(['file_search.api_key' => 'Synthetic-secret']);
    $run = c2Run();
    c2Request($run);
    Bus::assertDispatched(AdvanceFileSearchPreparation::class, function ($job) use ($run) {
        $serialized = serialize($job);
        expect($job->runId)->toBe($run->id);
        foreach (['projects/', 'api_key', 'sha256', 'private_path', 'execution_policy_snapshot', 'requested_by_user_id', 'verification_checkpoint', 'Synthetic-secret'] as $forbidden) {
            expect($serialized)->not->toContain($forbidden);
        }
        expect(array_keys(get_object_vars($job)))->not->toContain('run', 'user', 'project');

        return true;
    });
    (new AdvanceFileSearchPreparation(PHP_INT_MAX))->handle(app(LocalPreparationWork::class));
});

test('existing unrequested local preparation preserves correlations when requested', function () {
    $run = c2Run();
    $preparation = (new RunFileSearch)->forceFill(['run_id' => $run->id, 'correlation_key' => (string) Str::uuid()]);
    $preparation->save();
    $selected = $run->runDocuments()->first();
    $association = (new RunFileSearchDocument)->forceFill([
        'run_document_id' => $selected->id, 'run_id' => $run->id, 'correlation_key' => (string) Str::uuid(),
    ]);
    $association->save();
    expect(c2Request($run)->correlation_key)->toBe($preparation->correlation_key)
        ->and($association->fresh()->getAttribute('correlation_key'))->toBe($association->getAttribute('correlation_key'))
        ->and(RunFileSearchDocument::count())->toBe(5);
    Bus::assertDispatchedTimes(AdvanceFileSearchPreparation::class, 1);
});

test('remote intent excludes local recovery without appending any observation', function () {
    $run = c2Run();
    $preparation = c2Request($run);
    $intent = FileSearchFixtures::intent($preparation);
    Bus::fake();
    $this->travel(301)->seconds();
    expect(app(RecoverFileSearchDispatches::class)->handle())->toBe(0);
    (new AdvanceFileSearchPreparation($run->id))->handle(app(LocalPreparationWork::class));
    expect(FileSearchOperation::count())->toBe(1)->and($intent->observations()->count())->toBe(0)
        ->and($intent->fresh()->state->value)->toBe('prepared');
    Bus::assertNothingDispatched();
});

test('competing request is excluded by physical lock and retries with same preparation', function () {
    $run = c2Run();
    $marker = storage_path('framework/testing/c2-'.bin2hex(random_bytes(8)));
    $worker = new Process([PHP_BINARY, base_path('tests/Support/file_search_request_worker.php'), (string) $run->id, Storage::disk('documents')->path(''), $marker], base_path(), [
        'APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => 'stateoftheart_testing',
        'GEMINI_API_KEY' => '', 'GEMINI_PROBE_ALLOW_REAL' => 'false',
    ], null, 25);
    $worker->start();
    try {
        $end = microtime(true) + 10;
        while (! is_file($marker.'.ready') && $worker->isRunning() && microtime(true) < $end) {
            usleep(10000);
        }
        expect(is_file($marker.'.ready'))->toBeTrue();
        expect(fn () => c2Request($run))->toThrow(ProjectFilesBusy::class);
        file_put_contents($marker.'.release', 'release');
        $worker->wait();
        expect($worker->getExitCode())->toBe(0);
        $key = json_decode($worker->getOutput(), true, flags: JSON_THROW_ON_ERROR)['correlation_key'];
        expect(c2Request($run)->correlation_key)->toBe($key)
            ->and(RunFileSearch::count())->toBe(1)->and(RunFileSearchDocument::count())->toBe(5);
        Bus::assertNothingDispatched();
    } finally {
        file_put_contents($marker.'.release', 'release');
        if ($worker->isRunning()) {
            $worker->stop();
        }
        @unlink($marker.'.ready');
        @unlink($marker.'.release');
    }
});
