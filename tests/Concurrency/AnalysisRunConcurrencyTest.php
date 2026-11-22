<?php

use App\Actions\CreateAnalysisRun;
use App\Actions\DeleteDocument;
use App\Actions\DeleteProject;
use App\Actions\TransitionAnalysisRun;
use App\Enums\AnalysisRunStatus;
use App\Enums\DocumentStatus;
use App\Enums\ProjectStatus;
use App\Exceptions\DocumentOperationFailed;
use App\Exceptions\ProjectFilesBusy;
use App\Models\AnalysisRun;
use App\Models\RunDocument;
use App\Services\Analysis\AnalysisConfiguration;
use App\Support\TestingDatabaseGuard;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;
use Tests\Support\AnalysisRunFixtures as Fixtures;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(DatabaseMigrations::class);

beforeEach(function () {
    TestingDatabaseGuard::assertSafe(app());
    Storage::fake('documents', ['throw' => true]);
});

function analysisTestingConnection(): Connection
{
    $settings = config('database.connections.pgsql');
    TestingDatabaseGuard::assertConfiguration('testing', 'pgsql', $settings, false);
    $settings['name'] = 'analysis_concurrency_'.bin2hex(random_bytes(8));
    $connection = DB::build($settings);
    TestingDatabaseGuard::assertIdentity($connection->selectOne('select current_database() as name')->name);
    $connection->statement("SET lock_timeout TO '200ms'");
    $connection->statement("SET statement_timeout TO '2s'");

    return $connection;
}

function analysisLockTimeout(Closure $operation): void
{
    try {
        $operation();
    } catch (QueryException $exception) {
        expect($exception->getCode())->toBe('55P03');

        return;
    }
    test()->fail('An analysis operation bypassed the row lock.');
}

test('independent creation excludes deletion and duplicate creation then retries idempotently', function () {
    $project = Fixtures::project();
    $document = $project->documents()->first();
    $key = (string) Str::uuid();
    $marker = storage_path('framework/testing/f22-'.bin2hex(random_bytes(8)));
    $worker = new Process([PHP_BINARY, base_path('tests/Support/analysis_run_worker.php'), (string) $project->id, $key, Storage::disk('documents')->path(''), $marker], base_path(), [
        'APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => 'stateoftheart_testing',
        'GEMINI_API_KEY' => '', 'GEMINI_PROBE_ALLOW_REAL' => 'false',
    ], null, 25);
    $worker->start();
    try {
        $end = microtime(true) + 10;
        while (! is_file($marker.'.ready') && $worker->isRunning() && microtime(true) < $end) {
            usleep(10000);
        }
        if (! is_file($marker.'.ready')) {
            throw new RuntimeException('Analysis worker failed to become ready: '.$worker->getErrorOutput());
        }
        expect(fn () => app(CreateAnalysisRun::class)->handle($project->user, $project, Fixtures::ids($project), $key))->toThrow(ProjectFilesBusy::class);
        expect(fn () => app(DeleteDocument::class)->handle($project->user, $project, $document))->toThrow(ProjectFilesBusy::class);
        expect(fn () => app(DeleteProject::class)->handle($project->user, $project))->toThrow(ProjectFilesBusy::class);
        expect($project->fresh()->status)->toBe(ProjectStatus::Draft)
            ->and($document->fresh()->status)->toBe(DocumentStatus::Stored)
            ->and(AnalysisRun::count())->toBe(0);
        Storage::disk('documents')->assertExists($document->private_path);
        file_put_contents($marker.'.release', 'release');
        $worker->wait();
        expect($worker->getExitCode())->toBe(0);
        $workerRun = json_decode($worker->getOutput(), true, flags: JSON_THROW_ON_ERROR)['run_id'];
        $run = app(CreateAnalysisRun::class)->handle($project->user, $project, Fixtures::ids($project), $key);
        expect($run->id)->toBe($workerRun)->and(AnalysisRun::count())->toBe(1)->and(RunDocument::count())->toBe(5);
        expect(fn () => app(CreateAnalysisRun::class)->handle($project->user, $project, Fixtures::ids($project), $key, array_replace(AnalysisConfiguration::defaults(), ['model_id' => 'other-candidate'])))->toThrow(ValidationException::class);
        expect(fn () => app(DeleteDocument::class)->handle($project->user, $project, $document))->toThrow(DocumentOperationFailed::class);
    } finally {
        file_put_contents($marker.'.release', 'release');
        $worker->stop(1);
        foreach (glob($marker.'.*') ?: [] as $file) {
            unlink($file);
        }
    }
});

test('creation and transition honor PostgreSQL row locks on independent connections', function () {
    $project = Fixtures::project();
    $run = Fixtures::run($project);
    $first = analysisTestingConnection();
    $second = analysisTestingConnection();
    $original = DB::getDefaultConnection();
    try {
        expect($first->selectOne('select pg_backend_pid() as id')->id)->not->toBe($second->selectOne('select pg_backend_pid() as id')->id);
        DB::setDefaultConnection($second->getName());
        $first->beginTransaction();
        $first->table('projects')->where('id', $project->id)->lockForUpdate()->first();
        analysisLockTimeout(fn () => Fixtures::run($project));
        $first->rollBack();
        $first->beginTransaction();
        $first->table('analysis_runs')->where('id', $run->id)->lockForUpdate()->first();
        analysisLockTimeout(fn () => app(TransitionAnalysisRun::class)->handle($project->user, $run, AnalysisRunStatus::Queued, AnalysisRunStatus::Running));
        $first->rollBack();
        $first->beginTransaction();
        $first->table('documents')->where('id', Fixtures::ids($project)[0])->lockForUpdate()->first();
        analysisLockTimeout(fn () => Fixtures::run($project));
        $first->rollBack();
        expect(AnalysisRun::count())->toBe(1)->and($run->fresh()->status)->toBe(AnalysisRunStatus::Queued);
    } finally {
        if ($first->transactionLevel() > 0) {
            $first->rollBack();
        }
        DB::setDefaultConnection($original);
        $first->disconnect();
        $second->disconnect();
    }
});

test('lost commit acknowledgement is recovered by the original idempotency key', function () {
    $project = Fixtures::project();
    $key = (string) Str::uuid();
    $armed = true;
    DB::getEventDispatcher()->listen(TransactionCommitted::class, static function (TransactionCommitted $event) use (&$armed): void {
        if ($armed && $event->connection->transactionLevel() === 0 && AnalysisRun::count() === 1) {
            $armed = false;
            throw new RuntimeException('Synthetic lost commit acknowledgement');
        }
    });
    $action = app(CreateAnalysisRun::class);
    expect(fn () => $action->handle($project->user, $project, Fixtures::ids($project), $key))->toThrow(RuntimeException::class, 'Synthetic lost commit acknowledgement');
    $persisted = AnalysisRun::query()->sole();
    $recovered = $action->handle($project->user, $project, Fixtures::ids($project), $key);
    expect($recovered->id)->toBe($persisted->id)->and(AnalysisRun::count())->toBe(1)->and(RunDocument::count())->toBe(5);
});
