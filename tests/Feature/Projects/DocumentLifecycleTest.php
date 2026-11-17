<?php

use App\Actions\DeleteDocument;
use App\Actions\DeleteProject;
use App\Actions\DownloadDocument;
use App\Actions\UploadDocument;
use App\Enums\DocumentStatus;
use App\Enums\ProjectStatus;
use App\Exceptions\DocumentOperationFailed;
use App\Exceptions\ProjectFilesBusy;
use App\Models\Document;
use App\Models\Project;
use App\Services\Documents\DocumentFiles;
use App\Services\Documents\ProjectFileLock;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\PdfFixtureFactory;

function privateDocument(Project $project, array $attributes = []): Document
{
    $bytes = PdfFixtureFactory::make('text').'% synthetic '.Str::uuid()."\n";
    $document = Document::factory()->for($project)->create(array_merge([
        'private_path' => 'projects/'.$project->id.'/'.Str::uuid().'.pdf',
        'original_name' => 'investigación.pdf', 'sha256' => hash('sha256', $bytes), 'size' => strlen($bytes),
    ], $attributes));
    Storage::disk('documents')->put($document->private_path, $bytes);

    return $document;
}
beforeEach(fn () => Storage::fake('documents', ['throw' => true]));

test('private downloads return original bytes and name without public caching', function () {
    $project = Project::factory()->create();
    $document = privateDocument($project);
    $original = Storage::disk('documents')->get($document->private_path);
    $response = $this->actingAs($project->user)->get(route('projects.documents.download', [$project, $document]));
    $response->assertOk()->assertDownload()->assertHeader('Content-Type', 'application/pdf')->assertHeader('X-Content-Type-Options', 'nosniff');
    expect($response->headers->get('Content-Disposition'))->toContain(rawurlencode($document->original_name))
        ->and($response->streamedContent())->toBe($original)
        ->and($response->headers->get('Cache-Control'))->toContain('no-store');
    $lease = app(ProjectFileLock::class)->acquire($project->id);
    $lease->release();
});
test('nested routes and policies reject cross owner and cross project documents', function () {
    $project = Project::factory()->create();
    $document = privateDocument($project);
    $other = Project::factory()->create();
    $this->actingAs($other->user)->getJson(route('projects.documents.download', [$project, $document]))->assertNotFound();
    $this->deleteJson(route('projects.documents.destroy', [$project, $document]), ['confirmed' => true])->assertNotFound();
    $owned = Project::factory()->for($project->user)->create();
    $this->actingAs($project->user)->getJson(route('projects.documents.download', [$owned, $document]))->assertNotFound();
    $this->deleteJson(route('projects.documents.destroy', [$owned, $document]), ['confirmed' => true])->assertNotFound();
    expect($document->fresh())->not->toBeNull();
});
test('authentication and explicit confirmation are required before deletion', function () {
    $project = Project::factory()->create();
    $document = privateDocument($project);
    $this->getJson(route('projects.documents.download', [$project, $document]))->assertUnauthorized();
    $this->deleteJson(route('projects.documents.destroy', [$project, $document]), ['confirmed' => true])->assertUnauthorized();
    $this->actingAs($project->user)->deleteJson(route('projects.documents.destroy', [$project, $document]))->assertUnprocessable()->assertJsonValidationErrors('confirmed');
    $this->deleteJson(route('projects.destroy', $project))->assertUnprocessable()->assertJsonValidationErrors('confirmed');
    Storage::disk('documents')->assertExists($document->private_path);
});
test('unpublished states cannot be downloaded', function (DocumentStatus $status) {
    $project = Project::factory()->create();
    $attributes = ['status' => $status];
    if ($status === DocumentStatus::Uploading) {
        $attributes += ['upload_token' => (string) Str::uuid(), 'upload_expires_at' => now()->addMinutes(5)];
    }
    $document = privateDocument($project, $attributes);
    $this->actingAs($project->user)->getJson(route('projects.documents.download', [$project, $document]))->assertForbidden();
})->with([DocumentStatus::Uploading, DocumentStatus::UploadFailed, DocumentStatus::Deleting, DocumentStatus::DeletionFailed]);
test('projects pending deletion block even stored document downloads', function (ProjectStatus $status) {
    $project = Project::factory()->create(['status' => $status]);
    $document = privateDocument($project);
    $this->actingAs($project->user)->getJson(route('projects.documents.download', [$project, $document]))->assertForbidden();
})->with([ProjectStatus::Deleting, ProjectStatus::DeletionFailed]);
test('missing and modified originals have distinct safe download responses', function (bool $missing) {
    $project = Project::factory()->create();
    $document = privateDocument($project);
    $missing ? Storage::disk('documents')->delete($document->private_path) : Storage::disk('documents')->put($document->private_path, str_repeat('x', $document->size));
    $this->actingAs($project->user)->getJson(route('projects.documents.download', [$project, $document]))->assertStatus($missing ? 404 : 409)->assertJsonMissingPath('trace')->assertJsonMissingPath('file');
    expect($document->fresh()->status)->toBe(DocumentStatus::Stored);
})->with([true, false]);
test('individual deletion removes only its original and temporary file', function () {
    $project = Project::factory()->create();
    $document = privateDocument($project);
    $other = privateDocument($project);
    Storage::disk('documents')->put($document->private_path.'.part', 'partial own file');
    $this->actingAs($project->user)->delete(route('projects.documents.destroy', [$project, $document]), ['confirmed' => true])->assertSessionHasNoErrors()->assertRedirect(route('projects.show', $project));
    expect($document->fresh())->toBeNull()->and($other->fresh())->not->toBeNull();
    Storage::disk('documents')->assertMissing($document->private_path);
    Storage::disk('documents')->assertMissing($document->private_path.'.part');
    Storage::disk('documents')->assertExists($other->private_path);
    $this->deleteJson(route('projects.documents.destroy', [$project, $document]), ['confirmed' => true])->assertNotFound();
});
test('missing originals and recoverable document states can finish deletion', function (DocumentStatus $status) {
    $project = Project::factory()->create();
    $attributes = ['status' => $status];
    if ($status === DocumentStatus::Uploading) {
        $attributes += ['upload_token' => (string) Str::uuid(), 'upload_expires_at' => now()->subMinute()];
    }
    $document = privateDocument($project, $attributes);
    Storage::disk('documents')->delete($document->private_path);
    app(DeleteDocument::class)->handle($project->user, $project, $document);
    expect($document->fresh())->toBeNull();
})->with(DocumentStatus::cases());
test('active reservations block document and project removal without changes', function () {
    $project = Project::factory()->create();
    $document = privateDocument($project, ['status' => DocumentStatus::Uploading, 'upload_token' => (string) Str::uuid(), 'upload_expires_at' => now()->addMinute()]);
    $before = $document->fresh()->getAttributes();
    expect(fn () => app(DeleteDocument::class)->handle($project->user, $project, $document))->toThrow(DocumentOperationFailed::class);
    expect(fn () => app(DeleteProject::class)->handle($project->user, $project))->toThrow(DocumentOperationFailed::class);
    expect($document->fresh()->getAttributes())->toBe($before)->and($project->fresh()->status)->toBe(ProjectStatus::Draft);
});
test('corrupt originals are preserved and their failed deletion can be retried', function () {
    $project = Project::factory()->create();
    $document = privateDocument($project);
    $original = Storage::disk('documents')->get($document->private_path);
    Storage::disk('documents')->put($document->private_path, 'different');
    expect(fn () => app(DeleteDocument::class)->handle($project->user, $project, $document))->toThrow(DocumentOperationFailed::class);
    expect($document->fresh()->status)->toBe(DocumentStatus::DeletionFailed);
    Storage::disk('documents')->assertExists($document->private_path);
    Storage::disk('documents')->put($document->private_path, $original);
    app(DeleteDocument::class)->handle($project->user, $project, $document);
    expect($document->fresh())->toBeNull();
});
test('filesystem failure retains an intent and permits later deletion', function () {
    $project = Project::factory()->create();
    $document = privateDocument($project);
    $this->partialMock(DocumentFiles::class)->shouldReceive('deleteKnown')->once()->andThrow(new RuntimeException('simulated disk unavailable'));
    expect(fn () => app(DeleteDocument::class)->handle($project->user, $project, $document))->toThrow(DocumentOperationFailed::class);
    expect($document->fresh()->status)->toBe(DocumentStatus::DeletionFailed);
    Storage::disk('documents')->assertExists($document->private_path);
    $this->forgetMock(DocumentFiles::class);
    app(DeleteDocument::class)->handle($project->user, $project, $document);
    expect($document->fresh())->toBeNull();
});
test('database failure after unlink leaves metadata for safe retry', function () {
    $project = Project::factory()->create();
    $document = privateDocument($project);
    $fail = true;
    Document::deleting(static function (Document $row) use (&$fail, $document): void {
        if ($fail && $row->id === $document->id) {
            throw new RuntimeException('simulated database failure');
        }
    });
    try {
        expect(fn () => app(DeleteDocument::class)->handle($project->user, $project, $document))->toThrow(DocumentOperationFailed::class);
        expect($document->fresh()->status)->toBe(DocumentStatus::DeletionFailed);
        Storage::disk('documents')->assertMissing($document->private_path);
    } finally {
        $fail = false;
    }
    app(DeleteDocument::class)->handle($project->user, $project, $document);
    expect($document->fresh())->toBeNull();
});
test('unmanaged locations cannot delete another projects file', function () {
    $project = Project::factory()->create();
    $foreign = privateDocument(Project::factory()->create());
    $bad = Document::factory()->for($project)->create(['private_path' => $foreign->private_path.'.part']);
    expect(fn () => app(DeleteDocument::class)->handle($project->user, $project, $bad))->toThrow(DocumentOperationFailed::class);
    Storage::disk('documents')->assertExists($foreign->private_path);
    expect($bad->fresh())->not->toBeNull();
});
test('project deletion is bounded and continues without repeating removed documents', function () {
    $project = Project::factory()->create();
    for ($i = 0; $i < 12; $i++) {
        privateDocument($project);
    }
    $this->actingAs($project->user)->delete(route('projects.destroy', $project), ['confirmed' => true])->assertSessionHasNoErrors()->assertRedirect(route('projects.show', $project));
    expect($project->fresh()->status)->toBe(ProjectStatus::Deleting)->and($project->documents()->count())->toBe(2);
    $this->delete(route('profile.destroy'), ['password' => 'password'])->assertSessionHasErrors('projects');
    $this->assertAuthenticatedAs($project->user);
    $this->delete(route('projects.destroy', $project), ['confirmed' => true])->assertSessionHasNoErrors()->assertRedirect(route('projects.index'));
    expect($project->fresh())->toBeNull()->and(Storage::disk('documents')->allFiles())->toBe([]);
});
test('partial project failure preserves remaining rows and supports continuation', function () {
    $project = Project::factory()->create();
    $first = privateDocument($project);
    $second = privateDocument($project);
    $original = Storage::disk('documents')->get($second->private_path);
    Storage::disk('documents')->put($second->private_path, 'corrupt');
    expect(fn () => app(DeleteProject::class)->handle($project->user, $project))->toThrow(DocumentOperationFailed::class);
    expect($first->fresh())->toBeNull()->and($second->fresh())->not->toBeNull()->and($project->fresh()->status)->toBe(ProjectStatus::DeletionFailed);
    Storage::disk('documents')->put($second->private_path, $original);
    expect(app(DeleteProject::class)->handle($project->user, $project))->toBeTrue();
});
test('unreferenced project files preserve the project and stay untouched', function () {
    $project = Project::factory()->create();
    Storage::disk('documents')->put('projects/'.$project->id.'/unknown.bin', 'unrecognized file');
    expect(fn () => app(DeleteProject::class)->handle($project->user, $project))->toThrow(DocumentOperationFailed::class);
    expect($project->fresh()->status)->toBe(ProjectStatus::DeletionFailed);
    Storage::disk('documents')->assertExists('projects/'.$project->id.'/unknown.bin');
});
test('constructed streamed responses keep the lock until transmission or disposal', function () {
    $project = Project::factory()->create();
    $document = privateDocument($project);
    $response = app(DownloadDocument::class)->handle($project->user, $project, $document);
    expect(fn () => app(DeleteDocument::class)->handle($project->user, $project, $document))->toThrow(ProjectFilesBusy::class);
    unset($response);
    gc_collect_cycles();
    app(DeleteDocument::class)->handle($project->user, $project, $document);
    expect($document->fresh())->toBeNull();
});
test('expired writers cannot recreate a deleted reservation', function () {
    $project = Project::factory()->create();
    $file = UploadedFile::fake()->createWithContent('sample.pdf', PdfFixtureFactory::make('text'));
    $reservation = app(UploadDocument::class)->reserve($project->user, $project, [
        'original_name' => 'sample.pdf', 'sha256' => hash_file('sha256', $file->getPathname()), 'size' => $file->getSize(), 'mime' => 'application/pdf',
    ]);
    Document::query()->whereKey($reservation->id)->update(['upload_expires_at' => now()->subMinute()->format('Y-m-d H:i:sP')]);
    app(DeleteDocument::class)->handle($project->user, $project, $reservation);
    expect(fn () => app(DocumentFiles::class)->write($file, $reservation))->toThrow(RuntimeException::class);
    app(UploadDocument::class)->fail($reservation);
    expect(Storage::disk('documents')->allFiles())->toBe([]);
});

test('partial physical deletion keeps the remaining temporary file recoverable', function () {
    $project = Project::factory()->create();
    $document = privateDocument($project);
    $files = app(DocumentFiles::class);
    Storage::disk('documents')->put($document->private_path.'.part', 'own incomplete copy');
    $this->partialMock(DocumentFiles::class)->shouldReceive('deleteKnown')->once()->andReturnUsing(function (Document $row) use ($files): void {
        $files->disk()->delete($row->private_path);
        throw new RuntimeException('simulated temporary unlink failure');
    });
    expect(fn () => app(DeleteDocument::class)->handle($project->user, $project, $document))->toThrow(DocumentOperationFailed::class);
    expect($document->fresh()->status)->toBe(DocumentStatus::DeletionFailed);
    Storage::disk('documents')->assertMissing($document->private_path);
    Storage::disk('documents')->assertExists($document->private_path.'.part');
    $this->forgetMock(DocumentFiles::class);
    app(DeleteDocument::class)->handle($project->user, $project, $document);
    expect($document->fresh())->toBeNull();
    Storage::disk('documents')->assertMissing($document->private_path.'.part');
});

test('download integrity uses stored metadata even if the upload limit is later reduced', function () {
    $project = Project::factory()->create();
    $document = privateDocument($project);
    config(['documents.max_file_size_kb' => 0]);
    $response = $this->actingAs($project->user)->get(route('projects.documents.download', [$project, $document]));
    $response->assertOk();
    expect(hash('sha256', $response->streamedContent()))->toBe($document->sha256);
});

test('deletion diagnostics identify pending work and remain read only', function () {
    $project = Project::factory()->create();
    $document = privateDocument($project, ['status' => DocumentStatus::DeletionFailed]);
    $before = $document->fresh()->getAttributes();
    Artisan::call('documents:diagnose', ['--project' => $project->id]);
    expect(Artisan::output())->toContain('deletion_failed')
        ->and($document->fresh()->getAttributes())->toBe($before);
    Storage::disk('documents')->assertExists($document->private_path);
});

test('technical download failures and busy responses stay sanitized even in debug mode', function () {
    config(['app.debug' => true]);
    $project = Project::factory()->create();
    $document = privateDocument($project);
    $this->actingAs($project->user);
    $lease = app(ProjectFileLock::class)->acquire($project->id);
    try {
        $this->getJson(route('projects.documents.download', [$project, $document]))->assertStatus(409)
            ->assertJsonMissingPath('trace')->assertJsonMissingPath('file')->assertJsonCount(1);
    } finally {
        $lease->release();
    }
    $this->partialMock(DocumentFiles::class)->shouldReceive('verifiedStream')->once()
        ->andThrow(new RuntimeException('sensitive-private-path-must-never-escape'));
    $response = $this->getJson(route('projects.documents.download', [$project, $document]));
    $response->assertStatus(503)->assertJsonMissingPath('trace')->assertJsonMissingPath('file')->assertJsonCount(1);
    expect($response->getContent())->not->toContain('sensitive-private-path');
    expect($document->fresh()->status)->toBe(DocumentStatus::Stored);
});
