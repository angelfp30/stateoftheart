<?php

use App\Enums\ProjectStatus;
use App\Models\Document;
use App\Models\Project;
use App\Models\User;
use App\Services\Documents\DocumentFiles;
use App\Services\Documents\ProjectFileLock;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\PdfFixtureFactory;

beforeEach(fn () => Storage::fake('documents', ['throw' => true]));

function diagnosticDocument(Project $project): Document
{
    $bytes = PdfFixtureFactory::padded(2048);
    $document = Document::factory()->for($project)->create([
        'private_path' => 'projects/'.$project->id.'/'.Str::uuid().'.pdf',
        'sha256' => hash('sha256', $bytes), 'size' => strlen($bytes),
    ]);
    Storage::disk('documents')->put($document->private_path, $bytes);

    return $document;
}

test('diagnostic integrity remains independent of new upload admission limits', function () {
    $project = Project::factory()->create();
    $document = diagnosticDocument($project);
    config(['documents.max_file_size_kb' => 1]);
    expect(Artisan::call('documents:diagnose', ['--project' => $project->id]))->toBe(0)
        ->and(Artisan::output())->not->toContain('integrity_mismatch');
    $this->actingAs($project->user)->post(route('projects.documents.store', $project), [
        'file' => UploadedFile::fake()->createWithContent('new.pdf', PdfFixtureFactory::padded(2049)),
    ])->assertSessionHasErrors('file');
    expect($document->fresh()->sha256)->toBe(hash('sha256', Storage::disk('documents')->get($document->private_path)));
});

test('diagnostics include empty projects with persisted deletion intentions', function (ProjectStatus $status, string $issue) {
    $project = Project::factory()->create(['status' => $status]);
    $before = $project->fresh()->getAttributes();
    expect(Artisan::call('documents:diagnose', ['--project' => $project->id]))->toBe(1)
        ->and(Artisan::output())->toContain('project='.$project->id.' issue='.$issue)
        ->and($project->fresh()->getAttributes())->toBe($before);
})->with([
    [ProjectStatus::Deleting, 'project_deletion_pending'],
    [ProjectStatus::DeletionFailed, 'project_deletion_failed'],
]);

test('unknown directories and files remain visible and untouched including empty directories', function (bool $hasFile) {
    $project = Project::factory()->create(['status' => ProjectStatus::DeletionFailed]);
    $directory = 'projects/'.$project->id.'/unknown-sensitive-name';
    Storage::disk('documents')->makeDirectory($directory);
    if ($hasFile) {
        Storage::disk('documents')->put($directory.'/private-content.bin', 'synthetic retained bytes');
    }
    $paths = Storage::disk('documents')->allFiles();
    $dirs = Storage::disk('documents')->allDirectories();
    $before = $project->fresh()->getAttributes();
    expect(Artisan::call('documents:diagnose', ['--project' => $project->id]))->toBe(1);
    $output = Artisan::output();
    expect($output)->toContain('unreferenced_directory')->not->toContain('unknown-sensitive-name', 'private-content.bin', 'synthetic retained bytes');
    if ($hasFile) {
        expect($output)->toContain('unreferenced_file');
    }
    expect(Storage::disk('documents')->allFiles())->toBe($paths)
        ->and(Storage::disk('documents')->allDirectories())->toBe($dirs)
        ->and($project->fresh()->getAttributes())->toBe($before);
})->with([false, true]);

test('global diagnostics discover orphan namespaces and resources without disclosing locations', function () {
    Storage::disk('documents')->put('projects/999999/orphan.bin', 'synthetic orphan');
    Storage::disk('documents')->makeDirectory('projects/unknown-sensitive-directory');
    Storage::disk('documents')->put('projects/private.bin', 'synthetic');
    expect(Artisan::call('documents:diagnose'))->toBe(1)
        ->and(Artisan::output())->toContain('project=999999 issue=project_missing', 'unreferenced_directory', 'unreferenced_file')
        ->not->toContain('unknown-sensitive-directory', 'private.bin');
    expect(Storage::disk('documents')->directoryExists('projects/999999'))->toBeTrue();
});

test('a busy project is explicitly not checked and no partial findings escape', function () {
    $project = Project::factory()->create(['status' => ProjectStatus::DeletionFailed]);
    $lease = app(ProjectFileLock::class)->acquire($project->id);
    try {
        expect(Artisan::call('documents:diagnose', ['--project' => $project->id]))->toBe(1)
            ->and(Artisan::output())->toContain('project_busy_not_checked', 'projects checked: 0; not checked: 1')
            ->not->toContain('project_deletion_failed');
    } finally {
        $lease->release();
    }
    expect(Artisan::call('documents:diagnose', ['--project' => $project->id]))->toBe(1)
        ->and(Artisan::output())->toContain('project_deletion_failed', 'projects checked: 1; not checked: 0');
});

test('a failed diagnostic scan discards partial findings and releases its lease', function () {
    $project = Project::factory()->create(['status' => ProjectStatus::DeletionFailed]);
    $this->partialMock(DocumentFiles::class)->shouldReceive('assertLocation')->andThrow(new RuntimeException('secret path'));
    expect(Artisan::call('documents:diagnose', ['--project' => $project->id]))->toBe(1)
        ->and(Artisan::output())->toContain('storage_or_database_unavailable_not_checked', 'projects checked: 0; not checked: 1')
        ->not->toContain('project_deletion_failed', 'secret path');
    app(ProjectFileLock::class)->acquire($project->id)->release();
});

test('the complete documentary HTTP flow preserves original bytes and leaves no records or files', function () {
    $user = User::factory()->create();
    $this->actingAs($user)->post(route('projects.store'), ['title' => 'Integral F1.7', 'research_topic' => null])->assertSessionHasNoErrors();
    $project = $user->projects()->sole();
    foreach (['text', 'scan'] as $kind) {
        $this->withHeader('X-Document-Upload-Attempt', (string) Str::uuid())
            ->post(route('projects.documents.store', $project), [
                'file' => UploadedFile::fake()->createWithContent($kind.'.pdf', PdfFixtureFactory::make($kind)),
            ])->assertRedirect(route('projects.show', $project))->assertSessionHasNoErrors();
        $this->get(route('projects.show', $project))->assertOk();
    }
    expect($project->documents()->count())->toBe(2)->and($project->fresh()->research_topic)->toBeNull();
    expect(Artisan::call('documents:diagnose', ['--project' => $project->id]))->toBe(0);
    $document = $project->documents()->firstOrFail();
    $response = $this->get(route('projects.documents.download', [$project, $document]));
    $response->assertOk()->assertDownload($document->original_name);
    expect(hash('sha256', $response->streamedContent()))->toBe($document->sha256);
    $this->actingAs(User::factory()->create())->get(route('projects.documents.download', [$project, $document]))->assertNotFound();
    $this->actingAs($user)->delete(route('projects.documents.destroy', [$project, $document]), ['confirmed' => true])->assertSessionHasNoErrors();
    expect($project->documents()->count())->toBe(1);
    $this->delete(route('projects.destroy', $project), ['confirmed' => true])->assertRedirect(route('projects.index'))->assertSessionHasNoErrors();
    expect(Project::query()->whereKey($project->id)->exists())->toBeFalse()
        ->and(Document::query()->where('project_id', $project->id)->exists())->toBeFalse()
        ->and(Storage::disk('documents')->allFiles())->toBe([]);
    expect(Artisan::call('documents:diagnose'))->toBe(0);
});
