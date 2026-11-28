<?php

use App\Actions\UploadDocument;
use App\Enums\DocumentStatus;
use App\Enums\ProjectStatus;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Document;
use App\Models\Project;
use App\Models\User;
use App\Services\Documents\DocumentFiles;
use App\Services\Documents\PdfProbe;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\PdfFixtureFactory;

function pdfUpload(string $kind = 'text', string $name = 'article.pdf'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, PdfFixtureFactory::make($kind));
}

/** @return array<string, mixed> */
function reservationMetadata(UploadedFile $file): array
{
    return [
        'original_name' => 'article.pdf', 'sha256' => hash_file('sha256', $file->getPathname()),
        'size' => $file->getSize(), 'mime' => 'application/pdf',
        'pdf_structure_status' => 'valid_by_local_parser', 'text_diagnostic' => 'recovered',
        'diagnostic_code' => null, 'local_parser_version' => '2.13.1', 'local_inspected_at' => now(),
    ];
}

beforeEach(function () {
    Storage::fake('documents', ['throw' => true]);
});

test('real isolated PDF inspection accepts text and scanned documents over the Laravel upload route', function (string $kind, string $text) {
    $project = Project::factory()->create();
    $file = pdfUpload($kind);
    $this->actingAs($project->user)->post(route('projects.documents.store', $project), ['file' => $file])
        ->assertSessionHasNoErrors()->assertRedirect(route('projects.show', $project));
    $document = $project->documents()->sole();
    expect($document->status)->toBe(DocumentStatus::Stored)
        ->and($document->text_diagnostic->value)->toBe($text)
        ->and($document->sha256)->toBe(hash_file('sha256', $file->getPathname()))
        ->and($document->upload_token)->toBeNull()
        ->and(ltrim((string) $document->local_parser_version, 'v'))->toBe('2.13.1')
        ->and($document->private_path)->not->toContain('article');
    Storage::disk('documents')->assertExists($document->private_path);
    Storage::disk('documents')->assertMissing($document->private_path.'.part');
})->with([['text', 'recovered'], ['scan', 'not_recovered'], ['blank', 'not_recovered']]);

test('invalid and inconclusive PDFs do not create reservations or private files', function (string $kind) {
    $project = Project::factory()->create();
    $this->actingAs($project->user)->post(route('projects.documents.store', $project), ['file' => pdfUpload($kind)])
        ->assertSessionHasErrors('file');
    expect($project->documents()->count())->toBe(0)
        ->and(Storage::disk('documents')->allFiles())->toBe([]);
})->with(['fake', 'empty', 'truncated', 'bad-xref', 'encrypted', 'expansion']);

test('local text extraction errors do not reject structurally accepted PDFs', function () {
    $project = Project::factory()->create();
    $file = pdfUpload();
    $result = ['structure' => 'valid_by_local_parser', 'text_diagnostic' => 'error',
        'sha256' => hash_file('sha256', $file->getPathname()), 'bytes' => $file->getSize(),
        'reason' => 'local_text_extraction_failed', 'parser_version' => '2.13.1'];
    $this->mock(PdfProbe::class)->shouldReceive('inspect')->once()->andReturn($result);
    $this->actingAs($project->user)->post(route('projects.documents.store', $project), ['file' => $file])->assertSessionHasNoErrors();
    expect($project->documents()->sole()->text_diagnostic->value)->toBe('error');
});

test('the route hides foreign projects and refuses non draft projects before inspection', function () {
    $project = Project::factory()->create();
    $this->mock(PdfProbe::class)->shouldNotReceive('inspect');
    $this->post(route('projects.documents.store', $project), ['file' => pdfUpload()])->assertRedirect(route('login'));
    $this->actingAs(User::factory()->unverified()->create())->post(route('projects.documents.store', $project), ['file' => pdfUpload()])
        ->assertRedirect(route('verification.notice'));
    $this->actingAs(User::factory()->create())->post(route('projects.documents.store', $project), [])->assertNotFound();
    $project->status = ProjectStatus::Deleting;
    $project->save();
    $this->actingAs($project->user)->post(route('projects.documents.store', $project), ['file' => pdfUpload()])->assertForbidden();
    expect($project->documents()->count())->toBe(0);
});

test('multiple files and internal attributes are rejected', function (array $extra) {
    $project = Project::factory()->create();
    $this->actingAs($project->user)->post(route('projects.documents.store', $project), ['file' => pdfUpload(), ...$extra])
        ->assertSessionHasErrors();
    expect($project->documents()->count())->toBe(0);
})->with([
    [['sha256' => null]], [['status' => 'stored']], [['private_path' => '../public/file.pdf']],
    [['upload_token' => 'injected']], [['files' => []]], [['file' => [pdfUpload()]]],
]);

test('duplicate contents are rejected within one project even under a different filename', function () {
    $first = Project::factory()->create();
    $other = Project::factory()->for($first->user)->create();
    $this->actingAs($first->user);
    $this->post(route('projects.documents.store', $first), ['file' => pdfUpload()])->assertSessionHasNoErrors();
    $this->post(route('projects.documents.store', $first), ['file' => pdfUpload('text', 'renamed.pdf')])->assertSessionHasErrors('file');
    $this->post(route('projects.documents.store', $other), ['file' => pdfUpload()])->assertSessionHasNoErrors();
    expect($first->documents()->count())->toBe(1)->and($other->documents()->count())->toBe(1)
        ->and(Storage::disk('documents')->allFiles())->toHaveCount(2);
});

test('file and project size limits include their exact boundary', function () {
    config(['documents.max_file_size_kb' => 2, 'documents.max_project_size_kb' => 2]);
    $project = Project::factory()->create();
    $this->actingAs($project->user);
    $this->post(route('projects.documents.store', $project), [
        'file' => UploadedFile::fake()->createWithContent('boundary.pdf', PdfFixtureFactory::padded(2048)),
    ])->assertSessionHasNoErrors();
    $this->post(route('projects.documents.store', $project), ['file' => pdfUpload('scan')])->assertSessionHasErrors('file');
    $this->post(route('projects.documents.store', $project), [
        'file' => UploadedFile::fake()->createWithContent('over.pdf', PdfFixtureFactory::padded(2049)),
    ])->assertSessionHasErrors('file');
    expect($project->documents()->count())->toBe(1);
});

test('fifty documents and pending deletion records consume quota', function () {
    $project = Project::factory()->create();
    Document::factory()->for($project)->count(49)->create(['status' => DocumentStatus::Deleting]);
    $this->actingAs($project->user)->post(route('projects.documents.store', $project), ['file' => pdfUpload()])->assertSessionHasNoErrors();
    $this->post(route('projects.documents.store', $project), ['file' => pdfUpload('scan')])->assertSessionHasErrors('file');
    expect($project->documents()->count())->toBe(50);
});

test('active reservations and failed cleanup consume capacity but clean failures do not', function () {
    config(['documents.max_files_per_project' => 1]);
    $project = Project::factory()->create();
    $action = app(UploadDocument::class);
    $file = pdfUpload();
    $reservation = $action->reserve($project->user, $project, reservationMetadata($file));
    expect(fn () => $action->reserve($project->user, $project, reservationMetadata(pdfUpload('scan'))))
        ->toThrow(ValidationException::class);
    $reservation->transitionTo(DocumentStatus::UploadFailed);
    $reservation->error_code = 'upload_cleanup_pending';
    $reservation->save();
    expect($action->usage($project)['count'])->toBe(1);
    $reservation->error_code = 'upload_failed_clean';
    $reservation->save();
    expect($action->usage($project)['count'])->toBe(0);
    $this->actingAs($project->user)->post(route('projects.documents.store', $project), ['file' => $file])->assertSessionHasNoErrors();
    expect($project->documents()->sole()->id)->toBe($reservation->id);
});

test('expired reservations are reclaimed and old publishers or failures cannot modify the new upload', function () {
    $project = Project::factory()->create();
    $action = app(UploadDocument::class);
    $files = app(DocumentFiles::class);
    $file = pdfUpload();
    $old = $action->reserve($project->user, $project, reservationMetadata($file));
    $this->travel(6)->minutes();
    $current = $action->reserve($project->user, $project, reservationMetadata($file));
    expect($current->id)->toBe($old->id)->and($current->upload_token)->not->toBe($old->upload_token);
    // Simulate a paused writer returning after its reservation was replaced.
    expect(fn () => $files->write($file, $old))->toThrow(RuntimeException::class);
    expect(fn () => $action->publish($project->user, $old))->toThrow(ValidationException::class);
    $action->fail($old);
    expect($current->fresh()->upload_token)->toBe($current->upload_token);
    $files->write($file, $current);
    $stored = $action->publish($project->user, $current);
    $before = $stored->fresh()->getAttributes();
    $action->fail($old);
    expect($stored->fresh()->getAttributes())->toBe($before)
        ->and(Storage::disk('documents')->allFiles())->toHaveCount(1);
});

test('a failure after physical publication preserves the file and can be reconciled without another row', function (bool $expired) {
    $project = Project::factory()->create();
    $this->partialMock(DocumentFiles::class)->shouldReceive('publish')->once()->andReturnUsing(function (Document $document) {
        Storage::disk('documents')->move($document->private_path.'.part', $document->private_path);
        throw new RuntimeException('Simulated lost confirmation, never log private details.');
    });
    $this->actingAs($project->user)->post(route('projects.documents.store', $project), ['file' => pdfUpload()])->assertSessionHasErrors('file');
    $document = $project->documents()->sole();
    expect($document->status)->toBe(DocumentStatus::Uploading);
    Storage::disk('documents')->assertExists($document->private_path);
    if ($expired) {
        $this->travel(6)->minutes();
    }
    $this->post(route('projects.documents.store', $project), ['file' => pdfUpload()])->assertSessionHasNoErrors();
    expect($project->documents()->sole()->id)->toBe($document->id)
        ->and($document->fresh()->status)->toBe(DocumentStatus::Stored)
        ->and(Storage::disk('documents')->allFiles())->toHaveCount(1);
})->with([false, true]);

test('write failure leaves a reusable hash reservation and never publishes a partial file', function () {
    $project = Project::factory()->create();
    $this->partialMock(DocumentFiles::class)->shouldReceive('write')->once()->andThrow(new RuntimeException('Simulated disk failure'));
    $this->actingAs($project->user)->post(route('projects.documents.store', $project), ['file' => pdfUpload()])->assertSessionHasErrors('file');
    $document = $project->documents()->sole();
    expect($document->status)->toBe(DocumentStatus::UploadFailed)->and($document->error_code)->toBe('upload_failed_clean');
    $this->app->forgetInstance(DocumentFiles::class);
    $this->post(route('projects.documents.store', $project), ['file' => pdfUpload()])->assertSessionHasNoErrors();
    expect($project->documents()->sole()->id)->toBe($document->id)
        ->and($document->fresh()->status)->toBe(DocumentStatus::Stored);
});

test('private document summaries contain no location hashes tokens or raw diagnostic codes', function () {
    $project = Project::factory()->create();
    $this->actingAs($project->user)->post(route('projects.documents.store', $project), ['file' => pdfUpload()])->assertSessionHasNoErrors();
    $this->get(route('projects.show', $project))->assertInertia(fn (Assert $page) => $page
        ->where('canUpload', true)->has('documents', 1)->has('documents.0', 11)
        ->where('documents.0.bibliographic_metadata', null)->where('documents.0.can_edit_bibliography', true)
        ->missing('documents.0.private_path')->missing('documents.0.sha256')->missing('documents.0.upload_token')
        ->missing('documents.0.diagnostic_code'));
    $this->get('/storage/'.$project->documents()->sole()->private_path)->assertForbidden();
});

test('the diagnostic command reports expired missing and orphaned files without changing anything', function () {
    $project = Project::factory()->create();
    $action = app(UploadDocument::class);
    $document = $action->reserve($project->user, $project, reservationMetadata(pdfUpload()));
    $this->travel(6)->minutes();
    Storage::disk('documents')->put('projects/'.$project->id.'/orphan.part', 'synthetic');
    $before = $document->fresh()->getAttributes();
    $files = Storage::disk('documents')->allFiles();
    $code = Artisan::call('documents:diagnose', ['--project' => (string) $project->id]);
    $output = Artisan::output();
    expect($output)->toContain('expired_reservation')->toContain('unreferenced_file');
    expect($code)->toBe(1);
    expect($document->fresh()->getAttributes())->toBe($before)
        ->and(Storage::disk('documents')->allFiles())->toBe($files);
});

test('cleanup failure retains quota until a retry can remove the temporary attempt', function () {
    config(['documents.max_files_per_project' => 1]);
    $project = Project::factory()->create();
    $this->partialMock(DocumentFiles::class)->shouldReceive('write')->once()->andThrow(new RuntimeException('disk unavailable'));
    app(DocumentFiles::class)->shouldReceive('cleanTemporary')->once()->andReturn(false);
    $this->actingAs($project->user)->post(route('projects.documents.store', $project), ['file' => pdfUpload()])
        ->assertSessionHasErrors('file');
    $document = $project->documents()->sole();
    expect($document->error_code)->toBe('upload_cleanup_pending')
        ->and(app(UploadDocument::class)->usage($project)['count'])->toBe(1);
    $this->app->forgetInstance(DocumentFiles::class);
    $this->post(route('projects.documents.store', $project), ['file' => pdfUpload()])->assertSessionHasNoErrors();
    expect($project->documents()->sole()->id)->toBe($document->id)
        ->and($document->fresh()->status)->toBe(DocumentStatus::Stored);
});

test('a private copy with the same size but a different hash is never published', function () {
    $project = Project::factory()->create();
    $file = pdfUpload();
    $action = app(UploadDocument::class);
    $files = app(DocumentFiles::class);
    $document = $action->reserve($project->user, $project, reservationMetadata($file));
    $files->write($file, $document);
    Storage::disk('documents')->put($files->temporary($document),
        str_replace('Course', 'Coruse', file_get_contents($file->getPathname())));
    expect(fn () => $action->publish($project->user, $document))->toThrow(ValidationException::class);
    Storage::disk('documents')->assertMissing($document->private_path);
    $action->fail($document);
    expect($document->fresh()->error_code)->toBe('upload_failed_clean');
});

test('reservation expiry preserves its instant across PostgreSQL session timezones', function (string $timezone) {
    // This setting is local to the authorized testing transaction.
    DB::statement("SET LOCAL TIME ZONE '".$timezone."'");
    $this->freezeTime();
    $project = Project::factory()->create();
    $file = pdfUpload();
    $action = app(UploadDocument::class);
    $document = $action->reserve($project->user, $project, reservationMetadata($file));
    expect($document->fresh()->upload_expires_at->getTimestamp())
        ->toBe(now()->addSeconds((int) config('documents.upload_reservation_ttl_seconds'))->getTimestamp());
    app(DocumentFiles::class)->write($file, $document);
    $this->travel(5)->minutes();
    expect($document->fresh()->hasExpiredUploadReservation())->toBeTrue();
    expect(fn () => $action->publish($project->user, $document))->toThrow(ValidationException::class);
    Storage::disk('documents')->assertMissing($document->private_path);
})->with(['UTC', 'America/Bogota', 'Asia/Tokyo']);

test('diagnostics report missing corrupt and late temporary files without mutating stored documents', function () {
    $project = Project::factory()->create();
    $file = pdfUpload();
    $action = app(UploadDocument::class);
    $files = app(DocumentFiles::class);
    $document = $action->reserve($project->user, $project, reservationMetadata($file));
    $files->write($file, $document);
    $document = $action->publish($project->user, $document);
    foreach (['temporary' => 'unexpected_temporary_file', 'corrupt' => 'stored_integrity_mismatch', 'missing' => 'stored_file_missing'] as $mode => $issue) {
        if ($mode === 'temporary') {
            Storage::disk('documents')->put($files->temporary($document), 'synthetic late writer');
        } elseif ($mode === 'corrupt') {
            Storage::disk('documents')->put($document->private_path, 'synthetic altered content');
        } else {
            Storage::disk('documents')->delete($document->private_path);
        }
        $before = $document->fresh()->getAttributes();
        $paths = Storage::disk('documents')->allFiles();
        $hashes = [];
        foreach ($paths as $path) {
            $hashes[$path] = hash('sha256', Storage::disk('documents')->get($path));
        }
        expect(Artisan::call('documents:diagnose', ['--project' => (string) $project->id]))->toBe(1);
        expect(Artisan::output())->toContain($issue);
        expect($document->fresh()->getAttributes())->toBe($before)
            ->and(Storage::disk('documents')->allFiles())->toBe($paths);
        foreach ($hashes as $path => $hash) {
            expect(hash('sha256', Storage::disk('documents')->get($path)))->toBe($hash);
        }
    }
});

test('upload errors reach the Inertia form after the redirect without a success flash', function (string $kind, string $message) {
    $project = Project::factory()->create();
    $this->actingAs($project->user)->from(route('projects.show', $project));
    if ($kind === 'duplicate') {
        $this->post(route('projects.documents.store', $project), ['file' => pdfUpload()])->assertSessionHasNoErrors();
        $this->get(route('projects.show', $project))->assertOk();
        $file = pdfUpload('text', 'renamed.pdf');
    } elseif ($kind === 'quota') {
        config(['documents.max_files_per_project' => 1]);
        Document::factory()->for($project)->create(['status' => DocumentStatus::Deleting]);
        $file = pdfUpload();
    } elseif ($kind === 'oversize') {
        config(['documents.max_file_size_kb' => 1]);
        $file = UploadedFile::fake()->createWithContent('large.pdf', PdfFixtureFactory::padded(2048));
    } elseif ($kind === 'storage') {
        $files = $this->mock(DocumentFiles::class);
        $files->shouldReceive('write')->once()->andThrow(new RuntimeException('private technical details'));
        // Failure reconciliation checks for a final file, then cleans only its temporary file.
        $files->shouldReceive('finalExists')->andReturn(false);
        $files->shouldReceive('cleanTemporary')->andReturn(true);
        $file = pdfUpload();
    } else {
        $file = $kind === 'fake' ? pdfUpload('fake', 'notes.txt') : pdfUpload($kind);
    }
    $response = $this->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())])
        ->post(route('projects.documents.store', $project), ['file' => $file]);
    $response->assertRedirect(route('projects.show', $project))->assertSessionHasErrors(['file' => $message]);
    $this->withCookie(config('session.cookie'), session()->getId())->get(route('projects.show', $project))->assertOk()
        ->assertJsonPath('props.errors.file', $message)
        ->assertJsonMissingPath('flash.toast')
        ->assertDontSee('private technical details');
})->with([
    ['duplicate', 'Este PDF ya está cargado en el proyecto.'],
    ['fake', 'El contenido del archivo debe ser un PDF.'],
    ['truncated', 'El archivo presenta daños o una estructura PDF inválida.'],
    ['oversize', 'El archivo supera el tamaño máximo permitido.'],
    ['quota', 'El proyecto alcanzó el límite de documentos, incluidas sus reservas pendientes.'],
    ['storage', 'No se pudo completar o confirmar el almacenamiento. Puedes volver a enviar el mismo PDF; se comprobará el intento anterior.'],
]);

test('inspection failures give specific safe errors through Inertia without reserving the file', function (string $reason, string $expected) {
    $project = Project::factory()->create();
    $this->mock(PdfProbe::class)->shouldReceive('inspect')->once()->andReturn([
        'structure' => 'inconclusive', 'text_diagnostic' => 'error', 'reason' => $reason,
    ]);
    $this->actingAs($project->user)->from(route('projects.show', $project))->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())])
        ->post(route('projects.documents.store', $project), ['file' => pdfUpload()])
        ->assertRedirect(route('projects.show', $project))->assertSessionHasErrors('file');
    $this->withCookie(config('session.cookie'), session()->getId())->get(route('projects.show', $project))->assertOk()
        ->assertJsonPath('props.errors.file', fn ($message) => str_contains($message, $expected)
            && str_contains($message, 'No se ha almacenado.')
            && str_contains($message, 'no certifica corrupción'));
    expect($project->documents()->count())->toBe(0)
        ->and(Storage::disk('documents')->allFiles())->toBe([]);
})->with([
    ['local_parser_warning', 'emitió advertencias'],
    ['local_parser_failed', 'resultado es inconcluso'],
    ['local_no_readable_pages', 'resultado es inconcluso'],
    ['xref_unrecognized', 'resultado es inconcluso'],
    ['encryption_not_supported', 'PDF cifrado'],
    ['local_timeout', 'agotó el tiempo'],
    ['local_memory_limit', 'límite de memoria'],
    ['local_worker_failed', 'fallo técnico'],
    ['local_configuration_error', 'fallo técnico'],
]);

test('real scan inspection has no text but still returns a stored document and success flash to Inertia', function () {
    $project = Project::factory()->create();
    $this->actingAs($project->user)->from(route('projects.show', $project))->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())])
        ->post(route('projects.documents.store', $project), ['file' => pdfUpload('scan')])
        ->assertSessionHasNoErrors()->assertRedirect(route('projects.show', $project));
    $this->withCookie(config('session.cookie'), session()->getId())->get(route('projects.show', $project))->assertOk()
        ->assertJsonPath('props.errors', [])
        ->assertJsonPath('props.documents.0.status', 'stored')
        ->assertJsonPath('props.documents.0.text_diagnostic', 'not_recovered')
        ->assertJsonPath('flash.toast.type', 'success');
});
test('real inconclusive samples report their inspection reason without claiming corruption', function (string $kind, string $reason, string $message) {
    $project = Project::factory()->create();
    $file = pdfUpload($kind);
    $result = app(PdfProbe::class)->inspect($file->getPathname());
    expect($result['structure'])->toBe('inconclusive')->and($result['reason'])->toBe($reason);
    $this->actingAs($project->user)->postJson(route('projects.documents.store', $project), ['file' => $file])
        ->assertUnprocessable()
        ->assertJsonPath('errors.file.0', fn ($error) => str_contains($error, $message)
            && str_contains($error, 'no certifica corrupción'));
    expect($project->documents()->count())->toBe(0)
        ->and(Storage::disk('documents')->allFiles())->toBe([]);
})->with([
    ['encrypted', 'encryption_not_supported', 'PDF cifrado'],
    ['expansion', 'local_parser_warning', 'emitió advertencias'],
]);

test('sequential single-file Inertia visits confirm only their own upload attempt', function () {
    $project = Project::factory()->create();
    $this->actingAs($project->user)->from(route('projects.show', $project))->withHeaders([
        'X-Inertia' => 'true',
        'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
    ]);
    $ids = [];
    foreach (['text', 'scan', 'blank'] as $kind) {
        $attempt = (string) Str::uuid();
        $this->withHeader('X-Document-Upload-Attempt', $attempt)
            ->post(route('projects.documents.store', $project), ['file' => pdfUpload($kind)])
            ->assertSessionHasNoErrors()->assertRedirect(route('projects.show', $project));
        $response = $this->withCookie(config('session.cookie'), session()->getId())->get(route('projects.show', $project))
            ->assertOk()->assertJsonPath('flash.documentUpload.attempt', $attempt)
            ->assertJsonPath('flash.documentUpload.project_id', $project->id)
            ->assertJsonPath('flash.documentUpload.status', 'stored');
        $id = $response->json('flash.documentUpload.document_id');
        $ids[] = $id;
        expect($project->documents()->whereKey($id)->sole()->status)->toBe(DocumentStatus::Stored);
        $response->assertJsonMissingPath('flash.documentUpload.private_path')
            ->assertJsonMissingPath('flash.documentUpload.sha256')
            ->assertJsonMissingPath('flash.documentUpload.upload_token');
    }
    expect(array_unique($ids))->toHaveCount(3)
        ->and($project->documents()->count())->toBe(3)
        ->and(Storage::disk('documents')->allFiles())->toHaveCount(3);
});

test('a mixed sequential selection preserves successes around invalid files and renamed duplicates', function () {
    $project = Project::factory()->create();
    $this->actingAs($project->user)->from(route('projects.show', $project))->withHeaders([
        'X-Inertia' => 'true',
        'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
    ]);
    $sequence = [
        [pdfUpload('text'), true],
        [pdfUpload('truncated'), false],
        [pdfUpload('text', 'renamed.pdf'), false],
        [pdfUpload('scan'), true],
    ];
    foreach ($sequence as [$file, $success]) {
        $attempt = (string) Str::uuid();
        $result = $this->withHeader('X-Document-Upload-Attempt', $attempt)
            ->post(route('projects.documents.store', $project), ['file' => $file]);
        $result->assertRedirect(route('projects.show', $project));
        $success ? $result->assertSessionHasNoErrors() : $result->assertSessionHasErrors('file');
        $page = $this->withCookie(config('session.cookie'), session()->getId())->get(route('projects.show', $project))->assertOk();
        if ($success) {
            $page->assertJsonPath('flash.documentUpload.attempt', $attempt);
        } else {
            $page->assertJsonMissingPath('flash.documentUpload');
        }
    }
    expect($project->documents()->count())->toBe(2)
        ->and(Storage::disk('documents')->allFiles())->toHaveCount(2);
});

test('a retry after a lost successful response reports the duplicate without confirming a new attempt', function () {
    $project = Project::factory()->create();
    $oldAttempt = (string) Str::uuid();
    $newAttempt = (string) Str::uuid();
    $this->actingAs($project->user)->from(route('projects.show', $project))->withHeaders([
        'X-Inertia' => 'true',
        'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
    ])->withHeader('X-Document-Upload-Attempt', $oldAttempt)
        ->post(route('projects.documents.store', $project), ['file' => pdfUpload()])
        ->assertSessionHasNoErrors();
    // No redirected GET: simulate losing the response before the client consumes it.
    $this->withCookie(config('session.cookie'), session()->getId())->withHeader('X-Document-Upload-Attempt', $newAttempt)
        ->post(route('projects.documents.store', $project), ['file' => pdfUpload('text', 'renamed.pdf')])
        ->assertSessionHasErrors(['file' => 'Este PDF ya está cargado en el proyecto.']);
    $this->get(route('projects.show', $project))->assertOk()
        ->assertJsonPath('props.errors.file', 'Este PDF ya está cargado en el proyecto.')
        ->assertJsonMissingPath('flash.documentUpload')
        ->assertJsonPath('props.documents.0.status', 'stored');
    expect($project->documents()->count())->toBe(1)
        ->and(Storage::disk('documents')->allFiles())->toHaveCount(1);
});

test('upload attempt headers are optional and malformed values are never reflected as confirmations', function (string $header) {
    $project = Project::factory()->create();
    $this->actingAs($project->user)->from(route('projects.show', $project))->withHeaders([
        'X-Inertia' => 'true',
        'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
        'X-Document-Upload-Attempt' => $header,
    ])->post(route('projects.documents.store', $project), ['file' => pdfUpload()])->assertSessionHasNoErrors();
    $this->withCookie(config('session.cookie'), session()->getId())->get(route('projects.show', $project))
        ->assertOk()->assertJsonMissingPath('flash.documentUpload');
    expect($project->documents()->sole()->status)->toBe(DocumentStatus::Stored);
})->with(['', 'not-a-uuid']);

test('individual requests in a selection cannot exceed project limits or confirm a rejected file', function (bool $spaceLimit) {
    config(['documents.max_files_per_project' => $spaceLimit ? 50 : 1, 'documents.max_project_size_kb' => $spaceLimit ? 2 : 256000]);
    $project = Project::factory()->create();
    $first = $spaceLimit
        ? UploadedFile::fake()->createWithContent('full.pdf', PdfFixtureFactory::padded(2048))
        : pdfUpload();
    $this->actingAs($project->user)->from(route('projects.show', $project))->withHeaders([
        'X-Inertia' => 'true',
        'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
        'X-Document-Upload-Attempt' => (string) Str::uuid(),
    ])->post(route('projects.documents.store', $project), ['file' => $first])->assertSessionHasNoErrors();
    $this->withCookie(config('session.cookie'), session()->getId())->get(route('projects.show', $project))->assertOk();
    $this->withHeader('X-Document-Upload-Attempt', (string) Str::uuid())
        ->post(route('projects.documents.store', $project), ['file' => pdfUpload('scan')])->assertSessionHasErrors('file');
    $this->get(route('projects.show', $project))->assertOk()->assertJsonMissingPath('flash.documentUpload');
    expect($project->documents()->count())->toBe(1)
        ->and(Storage::disk('documents')->allFiles())->toHaveCount(1);
})->with([true, false]);

test('a client attempt identifier cannot authorize uploading to a foreign project', function () {
    $project = Project::factory()->create();
    $this->actingAs(User::factory()->create())
        ->withHeader('X-Document-Upload-Attempt', (string) Str::uuid())
        ->postJson(route('projects.documents.store', $project), ['file' => pdfUpload()])
        ->assertNotFound();
    expect($project->documents()->count())->toBe(0)
        ->and(Storage::disk('documents')->allFiles())->toBe([]);
});

test('a validation rejection clears an unread previous upload receipt while preserving unrelated flash', function () {
    $project = Project::factory()->create();
    $old = (string) Str::uuid();
    $this->actingAs($project->user)->from(route('projects.show', $project))->withHeaders([
        'X-Inertia' => 'true',
        'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
        'X-Document-Upload-Attempt' => $old,
    ])->post(route('projects.documents.store', $project), ['file' => pdfUpload()])->assertSessionHasNoErrors();
    Inertia::flash('unrelated', 'Preserved notice');
    session()->save();
    $this->withCookie(config('session.cookie'), session()->getId())
        ->withHeader('X-Document-Upload-Attempt', (string) Str::uuid())
        ->post(route('projects.documents.store', $project), ['file' => pdfUpload('fake', 'notes.txt')])
        ->assertSessionHasErrors('file');
    $this->get(route('projects.show', $project))->assertOk()
        ->assertJsonMissingPath('flash.documentUpload')->assertJsonMissingPath('flash.toast')
        ->assertJsonPath('flash.unrelated', 'Preserved notice');
    expect($project->documents()->count())->toBe(1);
});

test('an uncertain publication has a correlated error receipt and a retry confirms the recovered document', function () {
    $project = Project::factory()->create();
    $old = (string) Str::uuid();
    $this->partialMock(DocumentFiles::class)->shouldReceive('publish')->once()->andReturnUsing(function (Document $document) {
        Storage::disk('documents')->move($document->private_path.'.part', $document->private_path);
        throw new RuntimeException('Lost publication acknowledgment');
    });
    $this->actingAs($project->user)->from(route('projects.show', $project))->withHeaders([
        'X-Inertia' => 'true',
        'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
        'X-Document-Upload-Attempt' => $old,
    ])->post(route('projects.documents.store', $project), ['file' => pdfUpload()])->assertSessionHasErrors('file');
    $this->withCookie(config('session.cookie'), session()->getId())->get(route('projects.show', $project))->assertOk()
        ->assertJsonPath('flash.documentUploadError.attempt', $old)
        ->assertJsonPath('flash.documentUploadError.kind', 'unconfirmed')
        ->assertJsonMissingPath('flash.documentUpload');
    $id = $project->documents()->sole()->id;
    $fresh = (string) Str::uuid();
    $this->withHeader('X-Document-Upload-Attempt', $fresh)
        ->post(route('projects.documents.store', $project), ['file' => pdfUpload()])->assertSessionHasNoErrors();
    $this->get(route('projects.show', $project))->assertOk()
        ->assertJsonPath('flash.documentUpload.attempt', $fresh)
        ->assertJsonPath('flash.documentUpload.document_id', $id)
        ->assertJsonMissingPath('flash.documentUploadError');
    expect($project->documents()->count())->toBe(1)
        ->and($project->documents()->sole()->status)->toBe(DocumentStatus::Stored)
        ->and(Storage::disk('documents')->allFiles())->toHaveCount(1);
});

test('compact synthetic CMap is stored with original bytes and recovered text', function () {
    $project = Project::factory()->create();
    $file = pdfUpload('cmap-compact');
    $this->actingAs($project->user)->post(route('projects.documents.store', $project), ['file' => $file])
        ->assertSessionHasNoErrors()->assertRedirect(route('projects.show', $project));
    $document = $project->documents()->sole();
    expect($document->status)->toBe(DocumentStatus::Stored)
        ->and($document->text_diagnostic->value)->toBe('recovered')
        ->and($document->sha256)->toBe(hash_file('sha256', $file->getPathname()))
        ->and(Storage::disk('documents')->get($document->private_path))->toBe(PdfFixtureFactory::make('cmap-compact'));
});

test('malformed bfrange fails safely before reservations or private publication', function () {
    $project = Project::factory()->create();
    $file = UploadedFile::fake()->createWithContent('hostile.pdf', PdfFixtureFactory::cmap('<00000000><FFFFFFFF><0000>'));
    $this->actingAs($project->user)->post(route('projects.documents.store', $project), ['file' => $file])
        ->assertSessionHasErrors('file');
    expect($project->documents()->count())->toBe(0)
        ->and(Storage::disk('documents')->allFiles())->toBe([]);
});

test('a real unmapped glyph extraction failure still stores and downloads the unchanged private original', function () {
    $project = Project::factory()->create();
    $bytes = PdfFixtureFactory::cmap("<01> <01> <0041>\n", '0182');
    $file = UploadedFile::fake()->createWithContent('synthetic-unmapped-glyph.pdf', $bytes);
    $hash = hash('sha256', $bytes);
    $this->actingAs($project->user)->post(route('projects.documents.store', $project), ['file' => $file])
        ->assertRedirect(route('projects.show', $project))->assertSessionHasNoErrors();
    $document = $project->documents()->sole();
    expect($document->status)->toBe(DocumentStatus::Stored)
        ->and($document->pdf_structure_status->value)->toBe('valid_by_local_parser')
        ->and($document->text_diagnostic->value)->toBe('error')
        ->and($document->diagnostic_code)->toBe('local_text_extraction_failed')
        ->and($document->sha256)->toBe($hash)
        ->and($document->size)->toBe(strlen($bytes))
        ->and(Storage::disk('documents')->get($document->private_path))->toBe($bytes)
        ->and(hash_file('sha256', $file->getPathname()))->toBe($hash);
    Storage::disk('documents')->assertMissing($document->private_path.'.part');
    $response = $this->get(route('projects.documents.download', [$project, $document]));
    $response->assertOk()->assertDownload('synthetic-unmapped-glyph.pdf');
    $downloaded = $response->streamedContent();
    expect($downloaded)->toBe($bytes)->and(hash('sha256', $downloaded))->toBe($hash);
    expect(Artisan::call('documents:diagnose', ['--project' => $project->id]))->toBe(0);
});
