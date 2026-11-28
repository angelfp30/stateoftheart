<?php

use App\Models\AnalysisRun;
use App\Models\User;
use App\Services\Products\ScientificProducts;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(DatabaseMigrations::class);

test('reads the bibliography baseline produced by the previous implementation', function () {
    // Public synthetic fixture key, never an application credential.
    config(['app.key' => 'base64:'.base64_encode(str_repeat('b', 32))]);
    app()->forgetInstance('encrypter');
    $disk = Storage::disk('scientific_products');
    $fixture = 'validation/bibliography/legacy-v1.json';
    $tables = ['users', 'projects', 'documents', 'analysis_runs', 'run_documents', 'run_scientific_processing', 'run_stages'];
    if (! $disk->exists($fixture)) {
        $this->markTestSkipped('Private pre-change v1 baseline not available; see bibliography evidence.');
    }
    $baseline = json_decode($disk->get($fixture), true, 512, JSON_THROW_ON_ERROR);

    foreach ($tables as $table) {
        foreach ($baseline['tables'][$table] as $row) {
            DB::table($table)->insert($row);
        }
    }
    expect($baseline['origin'])->toBe('2d7b4838b079d70f5378f81844660a60f724f5a7');
    Http::fake();
    $run = AnalysisRun::findOrFail($baseline['run_id']);
    $owner = User::findOrFail($baseline['owner_id']);
    expect($run->runDocuments()->whereNotNull('bibliographic_metadata_snapshot')->count())->toBe(0);
    $document = $run->runDocuments()->first()->document;
    $document->bibliographic_metadata = ['title' => 'Current metadata must not enter historical products'];
    $document->save();
    foreach ($baseline['manifest']['files'] as $name => $file) {
        expect(hash('sha256', app(ScientificProducts::class)->read($owner, $run, $name)))->toBe($file['sha256']);
    }
    expect(app(ScientificProducts::class)->generate($owner, $run))->toBe($baseline['manifest']);
    Http::assertNothingSent();
});
