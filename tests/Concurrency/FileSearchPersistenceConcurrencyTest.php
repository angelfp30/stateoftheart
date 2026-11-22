<?php

use App\Actions\CreateAnalysisRun;
use App\Enums\FileSearchOperationState;
use App\Models\RunFileSearch;
use App\Services\Analysis\AnalysisConfiguration;
use App\Support\TestingDatabaseGuard;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\AnalysisRunFixtures;
use Tests\Support\FileSearchFixtures;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(DatabaseMigrations::class);

beforeEach(fn () => Storage::fake('documents', ['throw' => true]));

function fileSearchTestingConnection(): Connection
{
    $settings = config('database.connections.pgsql');
    TestingDatabaseGuard::assertConfiguration('testing', 'pgsql', $settings, false);
    $settings['name'] = 'file_search_concurrency_'.bin2hex(random_bytes(8));
    $connection = DB::build($settings);
    TestingDatabaseGuard::assertIdentity($connection->selectOne('select current_database() as name')->name);
    $connection->statement("SET lock_timeout TO '200ms'");
    $connection->statement("SET statement_timeout TO '2s'");

    return $connection;
}

function fileSearchAssertLockTimeout(Closure $operation): void
{
    try {
        $operation();
    } catch (QueryException $exception) {
        expect($exception->getCode())->toBe('55P03');

        return;
    }
    test()->fail('File Search persistence bypassed a concurrent lock.');
}

test('concurrent preparation inserts are serialized by the unique run identity', function () {
    $project = AnalysisRunFixtures::project();
    $run = app(CreateAnalysisRun::class)->handle($project->user, $project, AnalysisRunFixtures::ids($project), (string) Str::uuid(), AnalysisConfiguration::defaults(2));
    $first = fileSearchTestingConnection();
    $second = fileSearchTestingConnection();
    $original = DB::getDefaultConnection();
    $data = ['run_id' => $run->id, 'correlation_key' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now()];
    try {
        expect($first->selectOne('select pg_backend_pid() as id')->id)->not->toBe($second->selectOne('select pg_backend_pid() as id')->id);
        $first->beginTransaction();
        $first->table('run_file_search')->insert($data);
        DB::setDefaultConnection($second->getName());
        fileSearchAssertLockTimeout(fn () => (new RunFileSearch)->forceFill($data)->save());
        $first->rollBack();
        (new RunFileSearch)->forceFill($data)->save();
        expect(RunFileSearch::count())->toBe(1)->and($run->fresh()->status->value)->toBe('queued');
    } finally {
        if ($first->transactionLevel() > 0) {
            $first->rollBack();
        }
        DB::setDefaultConnection($original);
        $first->disconnect();
        $second->disconnect();
    }
});

test('appending an observation locks the immutable intent before checking its history', function () {
    $intent = FileSearchFixtures::intent(FileSearchFixtures::preparation());
    $before = $intent->fresh()->getAttributes();
    $first = fileSearchTestingConnection();
    $second = fileSearchTestingConnection();
    $original = DB::getDefaultConnection();
    try {
        $first->beginTransaction();
        $first->table('file_search_operations')->where('id', $intent->id)->lockForUpdate()->first();
        DB::setDefaultConnection($second->getName());
        fileSearchAssertLockTimeout(fn () => FileSearchFixtures::observe($intent, FileSearchOperationState::Dispatched));
        $first->rollBack();
        FileSearchFixtures::observe($intent, FileSearchOperationState::Dispatched);
        expect($intent->observations()->count())->toBe(1)->and($intent->fresh()->getAttributes())->toBe($before);
        expect(fn () => FileSearchFixtures::observe($intent, FileSearchOperationState::Dispatched))->toThrow(LogicException::class);
    } finally {
        if ($first->transactionLevel() > 0) {
            $first->rollBack();
        }
        DB::setDefaultConnection($original);
        $first->disconnect();
        $second->disconnect();
    }
});
