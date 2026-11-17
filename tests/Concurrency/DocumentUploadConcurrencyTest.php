<?php

use App\Actions\DeleteProject;
use App\Actions\UploadDocument;
use App\Exceptions\DocumentOperationFailed;
use App\Models\Document;
use App\Models\Project;
use App\Support\TestingDatabaseGuard;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(DatabaseMigrations::class);

beforeEach(fn () => Storage::fake('documents', ['throw' => true]));

function uploadTestingConnection(): Connection
{
    $settings = config('database.connections.pgsql');
    TestingDatabaseGuard::assertConfiguration('testing', 'pgsql', $settings, false);
    $settings['name'] = 'f14_concurrency_'.bin2hex(random_bytes(8));
    $connection = DB::build($settings);
    TestingDatabaseGuard::assertIdentity($connection->selectOne('select current_database() as name')->name);
    $connection->statement("SET lock_timeout TO '200ms'");
    $connection->statement("SET statement_timeout TO '2s'");

    return $connection;
}

/** @return array<string, mixed> */
function concurrentUploadMetadata(string $seed, int $size = 1024): array
{
    return ['original_name' => 'synthetic.pdf', 'sha256' => hash('sha256', $seed), 'size' => $size,
        'mime' => 'application/pdf', 'pdf_structure_status' => 'valid_by_local_parser', 'text_diagnostic' => 'not_recovered'];
}

function uploadLockTimeout(Closure $operation): void
{
    try {
        $operation();
        test()->fail('Upload operation bypassed the project lock.');
    } catch (QueryException $exception) {
        expect($exception->getCode())->toBe('55P03');
    }
}

test('concurrent reservations serialize duplicate hashes and the last available slot', function (bool $duplicate) {
    config(['documents.max_files_per_project' => 1]);
    $project = Project::factory()->create();
    $user = $project->user;
    $first = uploadTestingConnection();
    $second = uploadTestingConnection();
    $original = DB::getDefaultConnection();
    try {
        expect($first->selectOne('select pg_backend_pid() as id')->id)
            ->not->toBe($second->selectOne('select pg_backend_pid() as id')->id);
        DB::setDefaultConnection($first->getName());
        $first->beginTransaction();
        app(UploadDocument::class)->reserve($user, $project, concurrentUploadMetadata('first'));
        DB::setDefaultConnection($second->getName());
        $metadata = concurrentUploadMetadata($duplicate ? 'first' : 'second');
        uploadLockTimeout(fn () => app(UploadDocument::class)->reserve($user, $project, $metadata));
        $first->commit();
        expect(fn () => app(UploadDocument::class)->reserve($user, $project, $metadata))->toThrow(ValidationException::class);
        expect($project->documents()->count())->toBe(1);
    } finally {
        if ($first->transactionLevel() > 0) {
            $first->rollBack();
        }
        DB::setDefaultConnection($original);
        $first->disconnect();
        $second->disconnect();
    }
})->with([true, false]);

test('concurrent reservations cannot exceed the 250 MiB project quota', function () {
    $project = Project::factory()->create();
    $user = $project->user;
    Document::factory()->for($project)->count(24)->create(['size' => 10 * 1024 * 1024]);
    $first = uploadTestingConnection();
    $second = uploadTestingConnection();
    $original = DB::getDefaultConnection();
    try {
        DB::setDefaultConnection($first->getName());
        $first->beginTransaction();
        app(UploadDocument::class)->reserve($user, $project, concurrentUploadMetadata('fills-space', 10 * 1024 * 1024));
        DB::setDefaultConnection($second->getName());
        uploadLockTimeout(fn () => app(UploadDocument::class)->reserve($user, $project, concurrentUploadMetadata('over-space')));
        $first->commit();
        expect(fn () => app(UploadDocument::class)->reserve($user, $project, concurrentUploadMetadata('over-space')))
            ->toThrow(ValidationException::class);
        expect((int) $project->documents()->sum('size'))->toBe(250 * 1024 * 1024);
    } finally {
        if ($first->transactionLevel() > 0) {
            $first->rollBack();
        }
        DB::setDefaultConnection($original);
        $first->disconnect();
        $second->disconnect();
    }
});

test('project deletion cannot bypass an uncommitted upload reservation', function () {
    $project = Project::factory()->create();
    $user = $project->user;
    $first = uploadTestingConnection();
    $second = uploadTestingConnection();
    $original = DB::getDefaultConnection();
    try {
        DB::setDefaultConnection($first->getName());
        $first->beginTransaction();
        app(UploadDocument::class)->reserve($user, $project, concurrentUploadMetadata('reservation'));
        DB::setDefaultConnection($second->getName());
        uploadLockTimeout(fn () => app(DeleteProject::class)->handle($user, $project));
        $first->commit();
        expect(fn () => app(DeleteProject::class)->handle($user, $project))->toThrow(DocumentOperationFailed::class);
        expect($project->fresh())->not->toBeNull()->and($project->documents()->count())->toBe(1);
    } finally {
        if ($first->transactionLevel() > 0) {
            $first->rollBack();
        }
        DB::setDefaultConnection($original);
        $first->disconnect();
        $second->disconnect();
    }
});
