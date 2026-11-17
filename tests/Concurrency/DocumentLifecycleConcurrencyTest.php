<?php

use App\Actions\DeleteDocument;
use App\Actions\DeleteProject;
use App\Actions\DownloadDocument;
use App\Actions\UploadDocument;
use App\Enums\DocumentStatus;
use App\Exceptions\ProjectFilesBusy;
use App\Models\Document;
use App\Models\Project;
use App\Services\Documents\DocumentFiles;
use App\Services\Documents\ProjectFileLock;
use App\Support\TestingDatabaseGuard;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Support\PdfFixtureFactory;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(DatabaseMigrations::class);
beforeEach(function () {
    TestingDatabaseGuard::assertSafe(app());
    Storage::fake('documents', ['throw' => true]);
    $this->marker = storage_path('framework/testing/f16-process-'.bin2hex(random_bytes(8)));
});
afterEach(function () {
    foreach (glob($this->marker.'.*') ?: [] as $file) {
        unlink($file);
    }
});
function lifecycleWorker(string $mode, Project $project, Document $document, string $marker): Process
{
    $worker = new Process([PHP_BINARY, base_path('tests/Support/document_lifecycle_worker.php'), $mode, (string) $project->id, (string) $document->id, Storage::disk('documents')->path(''), $marker], base_path(), ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => 'stateoftheart_testing'], null, 20);
    $worker->start();
    $end = microtime(true) + 10;
    while (! is_file($marker.'.ready') && $worker->isRunning() && microtime(true) < $end) {
        usleep(10000);
    }
    if (! is_file($marker.'.ready')) {
        $worker->stop(0);
        throw new RuntimeException('Independent file worker did not become ready: '.$worker->getErrorOutput());
    }

    return $worker;
}
test('a deferred download in another process blocks deletion until the stream finishes', function () {
    $project = Project::factory()->create();
    $bytes = PdfFixtureFactory::make('text');
    $document = Document::factory()->for($project)->create(['private_path' => 'projects/'.$project->id.'/'.Str::uuid().'.pdf', 'sha256' => hash('sha256', $bytes), 'size' => strlen($bytes)]);
    Storage::disk('documents')->put($document->private_path, $bytes);
    $worker = lifecycleWorker('download', $project, $document, $this->marker);
    try {
        expect(fn () => app(DeleteDocument::class)->handle($project->user, $project, $document))->toThrow(ProjectFilesBusy::class);
        expect(fn () => app(DeleteProject::class)->handle($project->user, $project))->toThrow(ProjectFilesBusy::class);
        Storage::disk('documents')->assertExists($document->private_path);
    } finally {
        file_put_contents($this->marker.'.release', 'release');
        $worker->wait();
    }
    expect($worker->getExitCode())->toBe(0)->and(json_decode($worker->getOutput(), true)['download_hash'])->toBe($document->sha256);
    app(DeleteDocument::class)->handle($project->user, $project, $document);
    expect($document->fresh())->toBeNull();
});
test('expiry cannot bypass a physically active writer and late writes cannot recreate deleted files', function () {
    $project = Project::factory()->create();
    $file = UploadedFile::fake()->createWithContent('sample.pdf', PdfFixtureFactory::make('text'));
    $reservation = app(UploadDocument::class)->reserve($project->user, $project, [
        'original_name' => 'sample.pdf', 'sha256' => hash_file('sha256', $file->getPathname()), 'size' => $file->getSize(), 'mime' => 'application/pdf',
    ]);
    $worker = lifecycleWorker('write', $project, $reservation, $this->marker);
    try {
        Document::query()->whereKey($reservation->id)->update(['upload_expires_at' => now()->subMinute()->format('Y-m-d H:i:sP')]);
        expect(fn () => app(DeleteDocument::class)->handle($project->user, $project, $reservation))->toThrow(ProjectFilesBusy::class);
        expect($reservation->fresh()->status)->toBe(DocumentStatus::Uploading);
    } finally {
        file_put_contents($this->marker.'.release', 'release');
        $worker->wait();
    }
    expect($worker->getExitCode())->toBe(0);
    app(DeleteDocument::class)->handle($project->user, $project, $reservation);
    expect(fn () => app(DocumentFiles::class)->write($file, $reservation))->toThrow(RuntimeException::class);
    expect(Storage::disk('documents')->allFiles())->toBe([]);
});
test('two deletion attempts in different processes cannot share the project critical section', function () {
    $project = Project::factory()->create();
    $lease = app(ProjectFileLock::class)->acquire($project->id);
    $worker = new Process([PHP_BINARY, '-r', 'require "vendor/autoload.php"; $app=require "bootstrap/app.php"; $app->loadEnvironmentFrom(".env.testing"); $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); App\Support\TestingDatabaseGuard::assertSafe($app); try { app(App\Services\Documents\ProjectFileLock::class)->acquire((int)$argv[1]); exit(9); } catch(App\Exceptions\ProjectFilesBusy) { echo "blocked"; }', (string) $project->id], base_path(), ['APP_ENV' => 'testing', 'DB_DATABASE' => 'stateoftheart_testing'], null, 10);
    try {
        $worker->mustRun();
        expect($worker->getOutput())->toBe('blocked');
    } finally {
        $lease->release();
    }
    expect(app(DeleteProject::class)->handle($project->user, $project))->toBeTrue();
});
test('a lost acknowledgement after committed row deletion is reconciled without recreating metadata', function () {
    $project = Project::factory()->create();
    $bytes = PdfFixtureFactory::make('text');
    $document = Document::factory()->for($project)->create(['private_path' => 'projects/'.$project->id.'/'.Str::uuid().'.pdf', 'sha256' => hash('sha256', $bytes), 'size' => strlen($bytes)]);
    Storage::disk('documents')->put($document->private_path, $bytes);
    $armed = true;
    DB::getEventDispatcher()->listen(TransactionCommitted::class, static function (TransactionCommitted $event) use (&$armed, $document): void {
        if ($armed && $event->connection->transactionLevel() === 0 && ! Document::query()->whereKey($document->id)->exists()) {
            $armed = false;
            throw new RuntimeException('simulated lost acknowledgement after commit');
        }
    });
    try {
        app(DeleteDocument::class)->handle($project->user, $project, $document);
    } finally {
        $armed = false;
    }
    expect($document->fresh())->toBeNull();
    Storage::disk('documents')->assertMissing($document->private_path);
});

test('diagnostics refuse the physical publication or deletion interval in an independent process', function (string $mode) {
    $project = Project::factory()->create();
    $file = UploadedFile::fake()->createWithContent('sample.pdf', PdfFixtureFactory::make('text'));
    $document = app(UploadDocument::class)->reserve($project->user, $project, [
        'original_name' => 'sample.pdf', 'sha256' => hash_file('sha256', $file->getPathname()), 'size' => $file->getSize(), 'mime' => 'application/pdf',
    ]);
    app(DocumentFiles::class)->write($file, $document);
    if ($mode === 'delete') {
        $document = app(UploadDocument::class)->publish($project->user, $document);
    }
    $worker = lifecycleWorker($mode, $project, $document, $this->marker);
    try {
        $started = microtime(true);
        expect(Artisan::call('documents:diagnose', ['--project' => $project->id]))->toBe(1)
            ->and(Artisan::output())->toContain('project_busy_not_checked', 'projects checked: 0; not checked: 1')
            ->not->toContain('stored_file_missing', 'unconfirmed_final_file', 'unreferenced_file');
        expect(microtime(true) - $started)->toBeLessThan(3);
    } finally {
        file_put_contents($this->marker.'.release', 'release');
        $worker->wait();
    }
    expect($worker->getExitCode())->toBe(0);
    expect(Artisan::call('documents:diagnose', ['--project' => $project->id]))->toBe(0);
})->with(['publish', 'delete']);

test('a diagnostic shared lease permits downloads and excludes physical mutations in other processes', function () {
    $project = Project::factory()->create();
    $file = UploadedFile::fake()->createWithContent('sample.pdf', PdfFixtureFactory::make('text'));
    $document = app(UploadDocument::class)->handle($project->user, $project, $file);
    $worker = lifecycleWorker('diagnose', $project, $document, $this->marker);
    try {
        expect(fn () => app(DeleteDocument::class)->handle($project->user, $project, $document))->toThrow(ProjectFilesBusy::class);
        expect(fn () => app(UploadDocument::class)->reserve($project->user, $project, [
            'sha256' => str_repeat('a', 64), 'size' => 1, 'mime' => 'application/pdf', 'original_name' => 'another.pdf',
        ]))->toThrow(ProjectFilesBusy::class);
        $response = app(DownloadDocument::class)->handle($project->user, $project, $document);
        ob_start();
        $response->sendContent();
        $downloaded = ob_get_clean();
        expect(hash('sha256', $downloaded))->toBe($document->sha256);
    } finally {
        file_put_contents($this->marker.'.release', 'release');
        $worker->wait();
    }
    expect($worker->getExitCode())->toBe(0)->and($worker->getOutput())->toContain('projects checked: 1; not checked: 0');
});
