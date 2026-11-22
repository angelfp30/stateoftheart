<?php

use App\Actions\CreateAnalysisRun;
use App\Actions\DeleteAccount;
use App\Actions\DeleteDocument;
use App\Actions\DeleteProject;
use App\Actions\TransitionAnalysisRun;
use App\Enums\AnalysisRunStatus;
use App\Enums\DocumentStatus;
use App\Enums\ProjectStatus;
use App\Exceptions\DocumentOperationFailed;
use App\Models\AnalysisRun;
use App\Models\Document;
use App\Models\Project;
use App\Models\RunDocument;
use App\Models\User;
use App\Services\Analysis\AnalysisConfiguration;
use App\Services\Documents\DocumentFiles;
use App\Services\Documents\ProjectFileLock;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\AnalysisRunFixtures as Fixtures;

beforeEach(function () {
    Storage::fake('documents', ['throw' => true]);
    Bus::fake();
});

test('run creation freezes an explicit ordered selection without processing or network', function () {
    $project = Fixtures::project(6);
    $ids = array_reverse(array_slice(Fixtures::ids($project), 0, 5));
    $run = app(CreateAnalysisRun::class)->handle($project->user, $project, $ids, (string) Str::uuid());
    expect($run->status)->toBe(AnalysisRunStatus::Queued)
        ->and($run->started_at)->toBeNull()->and($run->finished_at)->toBeNull()
        ->and($run->configuration_snapshot)->toBe(AnalysisConfiguration::defaults())
        ->and($run->project->is($project))->toBeTrue()
        ->and($project->analysisRuns()->count())->toBe(1)
        ->and($run->runDocuments()->pluck('document_id')->all())->toBe($ids)
        ->and($run->getAttributes())->not->toHaveKey('user_id');
    foreach ($run->runDocuments as $index => $snapshot) {
        $document = $snapshot->document;
        expect($snapshot->position)->toBe($index + 1)
            ->and($snapshot->sha256_snapshot)->toBe($document->sha256)
            ->and($snapshot->original_name_snapshot)->toBe($document->original_name)
            ->and($snapshot->size_snapshot)->toBe($document->size)
            ->and($snapshot->mime_snapshot)->toBe($document->mime)
            ->and($snapshot->run->is($run))->toBeTrue()
            ->and($document->runDocuments()->count())->toBe(1);
    }
    // Factory defaults to not_recovered: absence of local text is eligible.
    Bus::assertNothingDispatched();
    Http::assertNothingSent();
});

test('zero to four selected PDFs cannot create a run and drafts remain editable', function (int $count) {
    $project = Fixtures::project($count);
    expect(fn () => Fixtures::run($project))->toThrow(ValidationException::class);
    $this->actingAs($project->user)->patch(route('projects.update', $project), ['title' => 'Borrador editable'])->assertSessionHasNoErrors();
    expect(AnalysisRun::count())->toBe(0)->and($project->fresh()->status)->toBe(ProjectStatus::Draft);
})->with([0, 1, 2, 3, 4]);

test('minimum applies to selected documents rather than project total', function () {
    $project = Fixtures::project(6);
    expect(fn () => app(CreateAnalysisRun::class)->handle($project->user, $project, array_slice(Fixtures::ids($project), 0, 4), (string) Str::uuid()))->toThrow(ValidationException::class);
    expect(AnalysisRun::count())->toBe(0);
});

test('blank or invalid topics are rejected without persistence', function (mixed $topic) {
    $project = Fixtures::project();
    $project->research_topic = $topic;
    $project->save();
    expect(fn () => Fixtures::run($project))->toThrow(ValidationException::class);
    expect(AnalysisRun::count())->toBe(0)->and(RunDocument::count())->toBe(0);
})->with([null, '', '  ', "\u{00A0}\u{2003}", str_repeat('x', 10001)]);

test('duplicate foreign and missing selections leave no partial records', function (string $kind) {
    $project = Fixtures::project();
    $ids = Fixtures::ids($project);
    $ids[4] = match ($kind) {
        'duplicate' => $ids[0],
        'foreign' => Fixtures::document(Project::factory()->for($project->user)->create())->id,
        'missing' => 999999999,
    };
    expect(fn () => app(CreateAnalysisRun::class)->handle($project->user, $project, $ids, (string) Str::uuid()))->toThrow(ValidationException::class);
    expect(AnalysisRun::count())->toBe(0)->and(RunDocument::count())->toBe(0);
})->with(['duplicate', 'foreign', 'missing']);

test('unpublished and structurally unapproved documents cannot be selected', function (string $field, string $value) {
    $project = Fixtures::project();
    $document = $project->documents()->first();
    DB::table('documents')->where('id', $document->id)->update([$field => $value]);
    expect(fn () => Fixtures::run($project))->toThrow(ValidationException::class);
    expect(AnalysisRun::count())->toBe(0);
})->with([
    ['status', 'upload_failed'], ['status', 'deleting'], ['status', 'deletion_failed'],
    ['pdf_structure_status', 'inconclusive'], ['pdf_structure_status', 'invalid'], ['pdf_structure_status', 'not_checked'],
    ['mime', 'text/plain'],
]);

test('active uploads are not eligible', function () {
    $project = Fixtures::project(4);
    $document = Document::factory()->uploading()->for($project)->create();
    expect(fn () => Fixtures::run($project))->toThrow(ValidationException::class);
    expect($document->fresh()->status)->toBe(DocumentStatus::Uploading)->and(AnalysisRun::count())->toBe(0);
});

test('original location size and hash are verified before persistence', function (string $damage) {
    $project = Fixtures::project();
    $document = $project->documents()->first();
    match ($damage) {
        'missing' => Storage::disk('documents')->delete($document->private_path),
        'size' => Storage::disk('documents')->put($document->private_path, 'short'),
        'hash' => Storage::disk('documents')->put($document->private_path, str_repeat('x', $document->size)),
        'location' => DB::table('documents')->where('id', $document->id)->update(['private_path' => '../outside.pdf']),
    };
    expect(fn () => Fixtures::run($project))->toThrow(DocumentOperationFailed::class);
    expect(AnalysisRun::count())->toBe(0)->and(RunDocument::count())->toBe(0);
})->with(['missing', 'size', 'hash', 'location']);

test('creation rolls back the run and all snapshots on a mid-insert failure', function () {
    $project = Fixtures::project();
    $count = 0;
    RunDocument::creating(function () use (&$count): void {
        if (++$count === 3) {
            throw new RuntimeException('Synthetic insert failure');
        }
    });
    try {
        expect(fn () => Fixtures::run($project))->toThrow(RuntimeException::class, 'Synthetic insert failure');
    } finally {
        RunDocument::flushEventListeners();
        RunDocument::clearBootedModels();
    }
    expect(AnalysisRun::count())->toBe(0)->and(RunDocument::count())->toBe(0);
});

test('idempotency normalizes UUID and configuration key order but permits deliberate repeats', function () {
    $project = Fixtures::project();
    $key = (string) Str::uuid();
    $action = app(CreateAnalysisRun::class);
    $first = $action->handle($project->user, $project, Fixtures::ids($project), strtoupper($key));
    $replay = $action->handle($project->user, $project, Fixtures::ids($project), $key, array_reverse(AnalysisConfiguration::defaults(), true));
    $new = Fixtures::run($project);
    expect($replay->id)->toBe($first->id)->and($new->id)->not->toBe($first->id)
        ->and($new->input_fingerprint)->toBe($first->input_fingerprint)
        ->and(AnalysisRun::count())->toBe(2)->and(RunDocument::count())->toBe(10);
});

test('reusing a key with changed inputs is a conflict without overwriting snapshots', function (string $change) {
    $project = Fixtures::project(6);
    $key = (string) Str::uuid();
    $ids = array_slice(Fixtures::ids($project), 0, 5);
    $action = app(CreateAnalysisRun::class);
    $first = $action->handle($project->user, $project, $ids, $key);
    $before = $first->fresh()->getAttributes();
    $configuration = AnalysisConfiguration::defaults();
    if ($change === 'topic') {
        $project->research_topic = 'Otro tema';
        $project->save();
    } elseif ($change === 'order') {
        $ids = array_reverse($ids);
    } elseif ($change === 'selection') {
        $ids[4] = Fixtures::ids($project)[5];
    } else {
        $configuration['model_id'] = 'candidate-model';
    }
    expect(fn () => $action->handle($project->user, $project, $ids, $key, $configuration))->toThrow(ValidationException::class);
    expect($first->fresh()->getAttributes())->toBe($before)->and(AnalysisRun::count())->toBe(1)->and(RunDocument::count())->toBe(5);
})->with(['topic', 'order', 'selection', 'configuration']);

test('idempotency keys are scoped to the project', function () {
    $key = (string) Str::uuid();
    foreach ([Fixtures::project(), Fixtures::project()] as $project) {
        app(CreateAnalysisRun::class)->handle($project->user, $project, Fixtures::ids($project), $key);
    }
    expect(AnalysisRun::count())->toBe(2);
});

test('invalid or sensitive configuration is rejected', function (array $changes) {
    $project = Fixtures::project();
    expect(fn () => app(CreateAnalysisRun::class)->handle($project->user, $project, Fixtures::ids($project), (string) Str::uuid(), array_replace(AnalysisConfiguration::defaults(), $changes)))->toThrow(ValidationException::class);
    expect(AnalysisRun::count())->toBe(0);
})->with([
    [['schema_version' => 2]], [['provider' => 'other']], [['capability_status' => 'enabled']],
    [['processing_enabled' => true]], [['processing_enabled' => 'false']], [['store_strategy' => 'shared']],
    [['api_key' => 'synthetic-secret']], [['private_path' => '/private/file']], [['rag_settings' => ['top_k' => 3]]],
    [['model_id' => 'https://example.com/model']],
]);

test('malformed requests and incomplete configuration are rejected', function () {
    $project = Fixtures::project();
    expect(fn () => app(CreateAnalysisRun::class)->handle($project->user, $project, Fixtures::ids($project), 'invalid-key'))->toThrow(ValidationException::class);
    expect(fn () => app(CreateAnalysisRun::class)->handle($project->user, $project, Fixtures::ids($project), (string) Str::uuid(), ['schema_version' => 1]))->toThrow(ValidationException::class);
});

test('owners alone can create view and transition analyses', function () {
    $project = Fixtures::project();
    $other = User::factory()->create();
    expect(fn () => app(CreateAnalysisRun::class)->handle($other, $project, Fixtures::ids($project), (string) Str::uuid()))->toThrow(AuthorizationException::class);
    $run = Fixtures::run($project);
    expect(Gate::forUser($other)->inspect('view', $run)->status())->toBe(404)
        ->and(Gate::forUser($other)->inspect('create', [AnalysisRun::class, $project])->status())->toBe(404)
        ->and(Gate::forUser($project->user)->allows('view', $run))->toBeTrue()
        ->and(Gate::forUser($project->user)->allows('update', $run))->toBeFalse()
        ->and(Gate::forUser($project->user)->allows('delete', $run))->toBeFalse()
        ->and(AnalysisRun::ownedBy($other)->count())->toBe(0)
        ->and(AnalysisRun::ownedBy($project->user)->count())->toBe(1);
    expect(fn () => app(TransitionAnalysisRun::class)->handle($other, $run, AnalysisRunStatus::Queued, AnalysisRunStatus::Running))->toThrow(AuthorizationException::class);
    auth()->logout();
    expect(Gate::allows('view', $run))->toBeFalse();
});

test('projects pending deletion cannot create analyses', function (ProjectStatus $status) {
    $project = Fixtures::project();
    $project->status = $status;
    // Set a fixture directly because draft -> deletion_failed is intentionally invalid.
    DB::table('projects')->where('id', $project->id)->update(['status' => $status->value]);
    expect(fn () => Fixtures::run($project->fresh()))->toThrow(AuthorizationException::class);
    expect(AnalysisRun::count())->toBe(0);
})->with([ProjectStatus::Deleting, ProjectStatus::DeletionFailed]);

test('model snapshots and terminal rows reject changes and mass assignment', function () {
    $project = Fixtures::project();
    $run = Fixtures::run($project);
    $snapshot = $run->runDocuments()->first();
    expect(fn () => $run->fill(['topic_snapshot' => 'Changed']))->toThrow(MassAssignmentException::class);
    expect(fn () => $snapshot->fill(['position' => 9]))->toThrow(MassAssignmentException::class);
    foreach (['id', 'project_id', 'idempotency_key', 'input_fingerprint', 'topic_snapshot', 'configuration_snapshot', 'created_at'] as $field) {
        $copy = $run->fresh();
        $copy->setAttribute($field, match ($field) {
            'id', 'project_id' => 999999,
            'configuration_snapshot' => ['changed' => true],
            'created_at' => now()->subDay(),
            default => 'changed',
        });
        expect(fn () => $copy->save())->toThrow(LogicException::class);
    }
    $snapshot->position = 9;
    expect(fn () => $snapshot->save())->toThrow(LogicException::class);
    expect(fn () => $snapshot->delete())->toThrow(LogicException::class);
    expect(fn () => $run->delete())->toThrow(LogicException::class);
    $project->research_topic = 'Tema posterior';
    $project->save();
    Fixtures::document($project);
    expect($run->fresh()->topic_snapshot)->not->toBe($project->research_topic)
        ->and($run->runDocuments()->count())->toBe(5);
});

test('rejected document and project deletion preserve all rows states and bytes', function (AnalysisRunStatus $status) {
    $project = Fixtures::project();
    $run = Fixtures::run($project);
    if ($status !== AnalysisRunStatus::Queued) {
        if (! in_array($status, [AnalysisRunStatus::Failed, AnalysisRunStatus::Cancelled], true)) {
            $run->transitionTo(AnalysisRunStatus::Running);
            $run->save();
        }
        if ($status !== AnalysisRunStatus::Running) {
            $run->transitionTo($status, in_array($status, [AnalysisRunStatus::Failed, AnalysisRunStatus::Interrupted], true) ? 'technical_failure' : null);
            $run->save();
        }
    }
    $document = $project->documents()->first();
    Storage::disk('documents')->put($document->private_path.'.part', 'preserved temporary');
    $rows = DB::table('documents')->orderBy('id')->get()->toJson();
    $beforeProject = $project->fresh()->getAttributes();
    $beforeRun = $run->fresh()->getAttributes();
    $files = [];
    foreach (Storage::disk('documents')->allFiles() as $path) {
        $files[$path] = Storage::disk('documents')->get($path);
    }
    expect(fn () => app(DeleteDocument::class)->handle($project->user, $project, $document))->toThrow(DocumentOperationFailed::class);
    expect(fn () => app(DeleteProject::class)->handle($project->user, $project))->toThrow(DocumentOperationFailed::class);
    expect(fn () => app(DeleteAccount::class)->handle($project->user))->toThrow(ValidationException::class);
    expect(DB::table('documents')->orderBy('id')->get()->toJson())->toBe($rows)
        ->and($project->fresh()->getAttributes())->toBe($beforeProject)
        ->and($run->fresh()->getAttributes())->toBe($beforeRun);
    foreach ($files as $path => $bytes) {
        expect(Storage::disk('documents')->get($path))->toBe($bytes);
    }
    $this->actingAs($project->user)->deleteJson(route('projects.documents.destroy', [$project, $document]), ['confirmed' => true])->assertUnprocessable();
    $this->deleteJson(route('projects.destroy', $project), ['confirmed' => true])->assertUnprocessable();
    expect(DB::table('documents')->orderBy('id')->get()->toJson())->toBe($rows)
        ->and($project->fresh()->getAttributes())->toBe($beforeProject);
})->with(AnalysisRunStatus::cases());

test('unreferenced documents and projects retain F1 deletion behavior', function () {
    $project = Fixtures::project();
    Fixtures::run($project);
    $unreferenced = Fixtures::document($project);
    app(DeleteDocument::class)->handle($project->user, $project, $unreferenced);
    expect($unreferenced->fresh())->toBeNull();
    Storage::disk('documents')->assertMissing($unreferenced->private_path);
    $other = Fixtures::project(2);
    expect(app(DeleteProject::class)->handle($other->user, $other))->toBeTrue()->and($other->fresh())->toBeNull();
});

test('identity is rechecked after physical verification and before insertion', function () {
    $project = Fixtures::project();
    $files = new class extends DocumentFiles
    {
        private bool $changed = false;

        public function verifiedStream(Document $document): mixed
        {
            $stream = parent::verifiedStream($document);
            if (! $this->changed) {
                $this->changed = true;
                DB::table('documents')->where('id', $document->id)->update(['sha256' => str_repeat('a', 64)]);
            }

            return $stream;
        }
    };
    $action = new CreateAnalysisRun($files, app(ProjectFileLock::class));
    expect(fn () => $action->handle($project->user, $project, Fixtures::ids($project), (string) Str::uuid()))->toThrow(ValidationException::class);
    expect(AnalysisRun::count())->toBe(0);
});
