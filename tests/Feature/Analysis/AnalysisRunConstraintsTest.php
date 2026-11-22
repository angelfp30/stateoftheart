<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AnalysisRunFixtures as Fixtures;

beforeEach(fn () => Storage::fake('documents', ['throw' => true]));

function assertAnalysisSqlConstraint(Closure $operation, array $states = ['23514']): void
{
    try {
        DB::transaction($operation);
    } catch (QueryException $exception) {
        expect($exception->getCode())->toBeIn($states);

        return;
    }
    test()->fail('Invalid analysis SQL was accepted.');
}

test('PostgreSQL enforces run input and temporal constraints when models are bypassed', function (array $changes) {
    $run = Fixtures::run(Fixtures::project());
    assertAnalysisSqlConstraint(fn () => DB::table('analysis_runs')->where('id', $run->id)->update($changes));
})->with([
    [['status' => 'unknown']], [['topic_snapshot' => ' ']], [['input_fingerprint' => str_repeat('G', 64)]],
    [['configuration_snapshot' => '[]']], [['configuration_snapshot' => 'null']],
    [['status' => 'running']], [['status' => 'interrupted']], [['status' => 'completed']],
    [['status' => 'failed', 'finished_at' => '2090-01-01T00:00:00Z']],
    [['finished_at' => '2000-01-01T00:00:00Z']], [['started_at' => '2000-01-01T00:00:00Z']],
    [['error_code' => 'secret detail']], [['error_code' => 'failure']],
    [['updated_at' => '2000-01-01T00:00:00Z']],
]);

test('PostgreSQL checks document snapshots and positive order', function (array $changes) {
    $snapshot = Fixtures::run(Fixtures::project())->runDocuments()->first();
    assertAnalysisSqlConstraint(fn () => DB::table('run_documents')->where('id', $snapshot->id)->update($changes));
})->with([
    [['sha256_snapshot' => 'short']], [['sha256_snapshot' => str_repeat('A', 64)]],
    [['size_snapshot' => 0]], [['original_name_snapshot' => ' ']], [['mime_snapshot' => 'text/plain']],
    [['position' => 0]], [['position' => -1]],
]);

test('creation and update timestamps are mandatory in PostgreSQL', function () {
    $run = Fixtures::run(Fixtures::project());
    foreach (['created_at', 'updated_at'] as $column) {
        assertAnalysisSqlConstraint(fn () => DB::table('analysis_runs')->where('id', $run->id)->update([$column => null]), ['23502']);
    }
    assertAnalysisSqlConstraint(fn () => DB::table('run_documents')->where('run_id', $run->id)->update(['created_at' => null]), ['23502']);
});

test('compound foreign keys prevent cross-project selections and missing references', function () {
    $project = Fixtures::project();
    $run = Fixtures::run($project);
    $snapshot = $run->runDocuments()->first();
    $other = Fixtures::project();
    $foreignRun = Fixtures::run($other);
    foreach ([['document_id' => Fixtures::ids($other)[0]], ['run_id' => $foreignRun->id], ['project_id' => $other->id], ['document_id' => 999999999], ['run_id' => 999999999]] as $change) {
        assertAnalysisSqlConstraint(fn () => DB::table('run_documents')->where('id', $snapshot->id)->update([...$change, 'position' => 99]), ['23503']);
    }
    assertAnalysisSqlConstraint(fn () => DB::table('analysis_runs')->where('id', $run->id)->update(['project_id' => 999999999]), ['23503', '23001']);
    assertAnalysisSqlConstraint(fn () => DB::table('documents')->where('id', $snapshot->document_id)->delete(), ['23503', '23001']);
    assertAnalysisSqlConstraint(fn () => DB::table('projects')->where('id', $project->id)->delete(), ['23503', '23001']);
    assertAnalysisSqlConstraint(fn () => DB::table('analysis_runs')->where('id', $run->id)->delete(), ['23503', '23001']);
});

test('PostgreSQL rejects duplicate idempotency keys documents and positions', function () {
    $run = Fixtures::run(Fixtures::project());
    $row = $run->getAttributes();
    unset($row['id']);
    assertAnalysisSqlConstraint(fn () => DB::table('analysis_runs')->insert($row), ['23505']);
    $snapshots = $run->runDocuments()->get();
    assertAnalysisSqlConstraint(fn () => DB::table('run_documents')->where('id', $snapshots[1]->id)->update(['document_id' => $snapshots[0]->document_id]), ['23505']);
    assertAnalysisSqlConstraint(fn () => DB::table('run_documents')->where('id', $snapshots[1]->id)->update(['position' => $snapshots[0]->position]), ['23505']);
});

test('temporal ordering rejects impossible running interrupted and terminal records', function (string $kind) {
    $run = Fixtures::run(Fixtures::project());
    $created = $run->created_at->copy()->startOfSecond();
    $changes = [
        'created_at' => $created->toISOString(),
        'updated_at' => $created->copy()->addSeconds(10)->toISOString(),
        'started_at' => $created->copy()->addSeconds(2)->toISOString(),
        'status' => 'running',
    ];
    $changes = array_replace($changes, match ($kind) {
        'start_before_create' => ['started_at' => $created->copy()->subSecond()->toISOString()],
        'interrupt_before_start' => ['status' => 'interrupted', 'interrupted_at' => $created->copy()->addSecond()->toISOString(), 'error_code' => 'transport'],
        'finish_before_start' => ['status' => 'completed', 'finished_at' => $created->copy()->addSecond()->toISOString()],
        'finish_after_update' => ['status' => 'completed', 'finished_at' => $created->copy()->addSeconds(11)->toISOString()],
    });
    assertAnalysisSqlConstraint(fn () => DB::table('analysis_runs')->where('id', $run->id)->update($changes));
})->with(['start_before_create', 'interrupt_before_start', 'finish_before_start', 'finish_after_update']);
