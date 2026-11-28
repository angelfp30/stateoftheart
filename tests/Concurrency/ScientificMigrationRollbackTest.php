<?php

use App\Models\RunScientificProcessing;
use App\Models\RunStage;
use App\Services\Analysis\ScientificProfile;
use App\Support\TestingDatabaseGuard;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AnalysisRunFixtures;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(DatabaseMigrations::class);

test('irreversible scientific rollback preserves schema history and migration registry before a future migrate', function (bool $history) {
    TestingDatabaseGuard::assertSafe(app());
    expect(DB::table('users')->count())->toBe(0); // Fresh isolation, including after the previous case's wipe.
    if ($history) {
        Storage::fake('documents', ['throw' => true]);
        $run = AnalysisRunFixtures::run(AnalysisRunFixtures::project());
        $snapshot = ScientificProfile::snapshot('gemini-4-hydrogen', 5);
        // Sentinel persistence only: no admission, scientific processing or HTTP.
        (new RunScientificProcessing)->forceFill(['run_id' => $run->id, 'requested_by_user_id' => $run->project->user_id,
            'snapshot' => $snapshot, 'fingerprint' => ScientificProfile::fingerprint($snapshot), 'status' => 'completed',
            'continuation_snapshot' => ['fixture' => 'retained-tail-snapshot']])->save();
        foreach (['P5', 'P6'] as $position => $phase) {
            $result = json_encode(['fixture' => 'retained-result', 'stage' => $phase], JSON_THROW_ON_ERROR);
            (new RunStage)->forceFill(['run_id' => $run->id, 'stage' => $phase, 'position' => $position + 1,
                'state' => $phase === 'P5' ? 'completed' : 'failed', 'error_code' => $phase === 'P5' ? null : 'invalid_candidate_references',
                'result_body' => $result, 'result_sha256' => hash('sha256', $result), 'completed_at' => now()])->save();
        }
    }
    $capture = static function (): array {
        return [
            'runs' => DB::table('analysis_runs')->orderBy('id')->get()->toJson(),
            'documents' => DB::table('documents')->orderBy('id')->get()->toJson(),
            'run_documents' => DB::table('run_documents')->orderBy('id')->get()->toJson(),
            'processing' => DB::table('run_scientific_processing')->orderBy('run_id')->get()->toJson(),
            'stages' => DB::table('run_stages')->orderBy('id')->get()->toJson(),
            'migrations' => DB::table('migrations')->orderBy('id')->get()->toJson(),
            'columns' => json_encode(DB::select("select table_name, column_name, data_type, is_nullable from information_schema.columns
                where table_schema = current_schema() and table_name in ('analysis_runs','documents','run_documents','run_stages','run_scientific_processing') order by table_name, ordinal_position"), JSON_THROW_ON_ERROR),
            'constraints' => json_encode(DB::select("select conname, pg_get_constraintdef(oid) as definition from pg_constraint
                where conrelid in ('analysis_runs'::regclass,'documents'::regclass,'run_documents'::regclass,'run_stages'::regclass,'run_scientific_processing'::regclass) order by conname"), JSON_THROW_ON_ERROR),
        ];
    };
    $path = database_path('migrations/2026_11_26_000002_allow_scientific_processing_tail.php');
    $migration = basename($path, '.php');
    $migrator = app('migrator');
    $repository = $migrator->getRepository();
    $batches = $repository->getMigrationBatches();
    expect($batches)->toHaveKey($migration);
    $batch = $batches[$migration];
    $laterMigrations = array_values(array_filter($repository->getRan(), fn ($name) => strcmp($name, $migration) > 0));
    // Exercise the regression with later migrations present, without relying on their number or batch.
    expect($laterMigrations)->not->toBeEmpty()
        ->and($repository->getMigrations(1)[0]->migration)->not->toBe($migration)
        ->and(array_column($repository->getMigrationsByBatch($batch), 'migration'))->toContain($migration)
        ->and(array_keys($migrator->getMigrationFiles([$path])))->toBe([$migration]);
    $before = $capture();
    expect(fn () => $migrator->rollback([$path], ['batch' => $batch]))->toThrow(RuntimeException::class,
        'Scientific processing tail migration cannot be rolled back: preserve the schema, snapshots and history.');
    expect($capture())->toBe($before)->and($repository->getRan())->toContain($migration, ...$laterMigrations);
    expect($migrator->run([database_path('migrations')]))->toBe([])->and($capture())->toBe($before);
    Http::assertNothingSent();
})->with([false, true]);
