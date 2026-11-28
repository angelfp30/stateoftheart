<?php

use App\Actions\CreateAnalysisRun;
use App\Services\Analysis\AnalysisConfiguration;
use App\Support\TestingDatabaseGuard;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\AnalysisRunFixtures;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(DatabaseMigrations::class);

test('bibliography editing and run creation respect the same PostgreSQL document locks', function () {
    Storage::fake('documents');
    $project = AnalysisRunFixtures::project();
    $document = $project->documents()->first();
    $owner = $project->user;
    $settings = config('database.connections.pgsql');
    TestingDatabaseGuard::assertConfiguration('testing', 'pgsql', $settings, false);
    $first = DB::build([...$settings, 'name' => 'bibliography_first']);
    $second = DB::build([...$settings, 'name' => 'bibliography_second']);
    foreach ([$first, $second] as $connection) {
        TestingDatabaseGuard::assertIdentity($connection->selectOne('select current_database() as name')->name);
        $connection->statement("SET lock_timeout TO '200ms'");
        $connection->statement("SET statement_timeout TO '2s'");
    }
    $original = DB::getDefaultConnection();
    try {
        DB::setDefaultConnection($second->getName());
        $this->actingAs($owner)->withoutExceptionHandling();
        foreach (['save', 'create'] as $operation) {
            $first->beginTransaction();
            $first->table('documents')->where('id', $document->id)->lockForUpdate()->first();
            try {
                if ($operation === 'save') {
                    $this->patch(route('projects.documents.bibliography', [$project, $document]),
                        ['bibliographic_metadata' => ['title' => 'Concurrent edit']]);
                } else {
                    app(CreateAnalysisRun::class)->handle($owner, $project, AnalysisRunFixtures::ids($project),
                        (string) Str::uuid(), AnalysisConfiguration::defaults());
                }
                $this->fail('Operation bypassed the document row lock.');
            } catch (QueryException $exception) {
                expect($exception->getCode())->toBe('55P03');
            } finally {
                $first->rollBack();
            }
        }
        expect($document->fresh()->bibliographic_metadata)->toBeNull()
            ->and($project->analysisRuns()->count())->toBe(0);
        $this->patch(route('projects.documents.bibliography', [$project, $document]),
            ['bibliographic_metadata' => ['title' => 'After lock release']])->assertSessionHasNoErrors();
        $run = app(CreateAnalysisRun::class)->handle($owner, $project, AnalysisRunFixtures::ids($project),
            (string) Str::uuid(), AnalysisConfiguration::defaults());
        expect($run->runDocuments()->where('document_id', $document->id)->first()->bibliographic_metadata_snapshot['title'])
            ->toBe('After lock release');
    } finally {
        if ($first->transactionLevel() > 0) {
            $first->rollBack();
        }
        DB::setDefaultConnection($original);
        $first->disconnect();
        $second->disconnect();
    }
});
