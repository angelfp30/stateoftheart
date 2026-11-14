<?php

use App\Enums\DocumentStatus;
use App\Enums\PdfStructureStatus;
use App\Enums\ProjectStatus;
use App\Enums\TextDiagnostic;
use App\Models\Document;
use App\Models\Project;
use App\Models\User;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** @param callable(): mixed $operation */
function expectPostgresConstraint(callable $operation, string|array $sqlState): void
{
    try {
        DB::transaction($operation);
    } catch (QueryException $exception) {
        expect($exception->getCode())->toBeIn(is_array($sqlState) ? $sqlState : [$sqlState]);

        return;
    }
    test()->fail('PostgreSQL accepted a row that violates a constraint.');
}

test('the actual test connection is the approved PostgreSQL database', function () {
    expect(DB::connection()->getDriverName())->toBe('pgsql')
        ->and(DB::selectOne('select current_database() as name')->name)->toBe('stateoftheart_testing');
});

test('drafts have an owner and allow no topic and no documents', function () {
    $user = User::factory()->create();
    $project = $user->projects()->create(['title' => 'Investigación de curso']);
    expect($project->status)->toBe(ProjectStatus::Draft)
        ->and($project->research_topic)->toBeNull()
        ->and($project->documents()->count())->toBe(0)
        ->and($project->user->is($user))->toBeTrue()
        ->and($user->projects()->first()->is($project))->toBeTrue();
});

test('documents relate to projects and local text absence does not imply incompatibility', function () {
    $document = Document::factory()->create();
    expect($document->project->documents()->first()->is($document))->toBeTrue()
        ->and($document->status)->toBe(DocumentStatus::Stored)
        ->and($document->pdf_structure_status)->toBe(PdfStructureStatus::ValidByLocalParser)
        ->and($document->text_diagnostic)->toBe(TextDiagnostic::NotRecovered)
        ->and($document->toArray())->not->toHaveKeys(['private_path', 'storage_disk', 'upload_token'])
        ->and($document->getAttributes())->not->toHaveKey('gemini_processing');
});

test('document hashes are unique within a project but reusable in another project', function () {
    $first = Document::factory()->create();
    $second = Document::factory()->create(['sha256' => $first->sha256]);
    expect($second->project_id)->not->toBe($first->project_id);
    expectPostgresConstraint(fn () => Document::factory()->create([
        'project_id' => $first->project_id, 'sha256' => $first->sha256,
    ]), '23505');
});

test('storage paths are unique for each disk', function () {
    $first = Document::factory()->create();
    expectPostgresConstraint(fn () => Document::factory()->create([
        'storage_disk' => $first->storage_disk, 'private_path' => $first->private_path,
    ]), '23505');
});

test('PostgreSQL prevents missing owners and projects and restrictive deletions', function () {
    $document = Document::factory()->create();
    $project = $document->project;
    expectPostgresConstraint(fn () => DB::table('projects')->where('id', $project->id)->delete(), ['23001', '23503']);
    expectPostgresConstraint(fn () => DB::table('users')->where('id', $project->user_id)->delete(), ['23001', '23503']);
    expectPostgresConstraint(fn () => DB::table('projects')->where('id', $project->id)->update(['user_id' => -1]), '23503');
    expectPostgresConstraint(fn () => DB::table('documents')->where('id', $document->id)->update(['project_id' => -1]), '23503');
});

test('PostgreSQL checks project titles and states even when Eloquent is bypassed', function (string $field, string $value) {
    $project = Project::factory()->create();
    expectPostgresConstraint(fn () => DB::table('projects')->where('id', $project->id)->update([$field => $value]), '23514');
})->with([
    'empty title' => ['title', ''],
    'whitespace title' => ['title', " \t\n"],
    'invalid state' => ['status', 'analyzing'],
]);

test('PostgreSQL checks document metadata and diagnostic domains', function (string $field, mixed $value) {
    $document = Document::factory()->create();
    expectPostgresConstraint(fn () => DB::table('documents')->where('id', $document->id)->update([$field => $value]), '23514');
})->with([
    'zero bytes' => ['size', 0],
    'negative bytes' => ['size', -1],
    'short hash' => ['sha256', 'abc'],
    'uppercase hash' => ['sha256', str_repeat('A', 64)],
    'invalid hash alphabet' => ['sha256', str_repeat('g', 64)],
    'invalid storage state' => ['status', 'processing'],
    'invalid PDF state' => ['pdf_structure_status', 'gemini_valid'],
    'invalid text state' => ['text_diagnostic', 'unsupported_by_gemini'],
    'empty disk' => ['storage_disk', ''],
    'empty private path' => ['private_path', ' '],
    'empty original filename' => ['original_name', ''],
    'empty MIME' => ['mime', ''],
]);

test('upload reservations require token and expiry only while uploading', function () {
    $document = Document::factory()->uploading()->create();
    expectPostgresConstraint(fn () => DB::table('documents')->where('id', $document->id)->update(['upload_token' => null]), '23514');
    expectPostgresConstraint(fn () => DB::table('documents')->where('id', $document->id)->update(['upload_expires_at' => null]), '23514');
    expectPostgresConstraint(fn () => DB::table('documents')->where('id', $document->id)->update(['status' => 'stored']), '23514');
});

test('failed and expired reservations can reuse the same row and hash without operational retry logic', function () {
    $document = Document::factory()->uploading()->create(['upload_expires_at' => now()->subMinute()]);
    $id = $document->id;
    $hash = $document->sha256;
    expect($document->hasExpiredUploadReservation())->toBeTrue();
    $document->transitionTo(DocumentStatus::UploadFailed);
    $document->save();
    expect($document->upload_token)->toBeNull()->and($document->upload_expires_at)->toBeNull();

    $document->upload_token = Str::uuid()->toString();
    $document->upload_expires_at = now()->addMinutes(5);
    $document->transitionTo(DocumentStatus::Uploading);
    $document->save();
    expect($document->fresh()->id)->toBe($id)
        ->and($document->fresh()->sha256)->toBe($hash)
        ->and($document->hasExpiredUploadReservation())->toBeFalse();
    expectPostgresConstraint(fn () => Document::factory()->create([
        'project_id' => $document->project_id, 'sha256' => $hash,
    ]), '23505');
});

test('project and document transitions reject invalid lifecycle changes', function () {
    $project = Project::factory()->create();
    expect(fn () => $project->transitionTo(ProjectStatus::DeletionFailed))->toThrow(LogicException::class);
    $project->transitionTo(ProjectStatus::Deleting);
    $project->save();
    $project->transitionTo(ProjectStatus::DeletionFailed);
    $project->save();
    $project->transitionTo(ProjectStatus::Deleting);
    $project->save();
    expect($project->fresh()->status)->toBe(ProjectStatus::Deleting);

    $document = Document::factory()->create();
    expect(fn () => $document->transitionTo(DocumentStatus::Uploading))->toThrow(LogicException::class);
    $document->transitionTo(DocumentStatus::Deleting);
    $document->save();
    $document->transitionTo(DocumentStatus::DeletionFailed);
    $document->save();
    $document->transitionTo(DocumentStatus::Deleting);
    $document->save();
    expect($document->fresh()->status)->toBe(DocumentStatus::Deleting);
});

test('model assignment cannot change protected form fields or persisted ownership', function () {
    $project = Project::factory()->create();
    $owner = $project->user_id;
    $project->fill(['title' => 'Updated draft', 'user_id' => -1, 'id' => -1, 'status' => 'deleting'])->save();
    expect($project->fresh()->user_id)->toBe($owner)
        ->and($project->fresh()->status)->toBe(ProjectStatus::Draft);
    $project->user_id = User::factory()->create()->id;
    expect(fn () => $project->save())->toThrow(LogicException::class);

    $document = Document::factory()->create();
    expect(fn () => $document->fill(['sha256' => str_repeat('a', 64)]))->toThrow(MassAssignmentException::class);
    foreach (['id', 'project_id', 'sha256', 'private_path', 'status', 'text_diagnostic', 'upload_token'] as $field) {
        expect($document->isFillable($field))->toBeFalse();
    }
    $document->private_path = 'another-file.pdf';
    expect(fn () => $document->save())->toThrow(LogicException::class);
});

test('default testing command guard rejects an unapproved connection before db wipe', function () {
    expect(fn () => Artisan::call('db:wipe', ['--database' => 'not_authorized']))
        ->toThrow(RuntimeException::class, 'Unsafe testing database connection.');
    expect(DB::table('users')->exists())->toBeFalse();
});

test('the documents disk is private and does not publish a serving route', function () {
    expect(config('filesystems.disks.documents.root'))->toBe(storage_path('app/private/documents'))
        ->and(config('filesystems.disks.documents.visibility'))->toBe('private')
        ->and(config('filesystems.disks.documents.serve'))->toBeFalse()
        ->and(config('filesystems.disks.documents.url'))->toBeNull();
});
