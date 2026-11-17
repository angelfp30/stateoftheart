<?php

use App\Actions\DeleteProject;
use App\Exceptions\DocumentOperationFailed;
use App\Models\Document;
use App\Models\Project;
use App\Support\TestingDatabaseGuard;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(DatabaseMigrations::class);

function projectCrudTestingConnection(): Connection
{
    $settings = config('database.connections.pgsql');
    TestingDatabaseGuard::assertConfiguration('testing', 'pgsql', $settings, false);
    $settings['name'] = 'f13_concurrency_'.bin2hex(random_bytes(8));
    $connection = DB::build($settings);
    TestingDatabaseGuard::assertIdentity($connection->selectOne('select current_database() as name')->name);
    $connection->statement("SET lock_timeout TO '200ms'");
    $connection->statement("SET statement_timeout TO '2s'");

    return $connection;
}

function assertProjectCrudLockTimeout(Closure $operation): void
{
    try {
        $operation();
        test()->fail('The operation bypassed the expected row lock.');
    } catch (QueryException $exception) {
        expect($exception->getCode())->toBe('55P03');
    }
}

test('project creation and updates respect account and project row locks through HTTP', function () {
    $project = Project::factory()->create();
    $user = $project->user;
    $first = projectCrudTestingConnection();
    $second = projectCrudTestingConnection();
    $original = DB::getDefaultConnection();

    try {
        expect($first->selectOne('select pg_backend_pid() as id')->id)
            ->not->toBe($second->selectOne('select pg_backend_pid() as id')->id);
        DB::setDefaultConnection($second->getName());
        $this->actingAs($user)->withoutExceptionHandling();

        $first->beginTransaction();
        $first->table('users')->where('id', $user->id)->lockForUpdate()->first();
        assertProjectCrudLockTimeout(fn () => $this->post(route('projects.store'), ['title' => 'Locked creation']));
        $first->rollBack();

        $first->beginTransaction();
        $first->table('projects')->where('id', $project->id)->lockForUpdate()->first();
        assertProjectCrudLockTimeout(fn () => $this->patch(route('projects.update', $project), ['title' => 'Locked update']));
        $first->rollBack();
        expect($project->fresh()->title)->toBe($project->title);
    } finally {
        if ($first->transactionLevel() > 0) {
            $first->rollBack();
        }
        DB::setDefaultConnection($original);
        $first->disconnect();
        $second->disconnect();
    }
});

test('project deletion and concurrent document insertion cannot bypass each other', function () {
    $project = Project::factory()->create();
    $user = $project->user;
    $document = Document::factory()->for($project)->raw();
    $first = projectCrudTestingConnection();
    $second = projectCrudTestingConnection();
    $original = DB::getDefaultConnection();

    try {
        DB::setDefaultConnection($second->getName());
        $first->beginTransaction();
        $first->table('projects')->where('id', $project->id)->lockForUpdate()->first();
        assertProjectCrudLockTimeout(fn () => $second->table('documents')->insert($document));
        $first->rollBack();

        $first->beginTransaction();
        $first->table('documents')->insert($document);
        assertProjectCrudLockTimeout(fn () => app(DeleteProject::class)->handle($user, $project));
        $first->commit();

        expect(fn () => app(DeleteProject::class)->handle($user, $project))->toThrow(DocumentOperationFailed::class)
            ->and($project->fresh())->not->toBeNull()
            ->and($project->documents()->count())->toBe(1);
    } finally {
        if ($first->transactionLevel() > 0) {
            $first->rollBack();
        }
        DB::setDefaultConnection($original);
        $first->disconnect();
        $second->disconnect();
    }
});
