<?php

use App\Actions\DeleteDocument;
use App\Actions\DeleteProject;
use App\Enums\AnalysisRunStatus;
use App\Enums\FileSearchCleanupStatus;
use App\Enums\FileSearchDocumentStatus;
use App\Enums\FileSearchOperationState;
use App\Enums\FileSearchPreparationStatus;
use App\Exceptions\DocumentOperationFailed;
use App\Models\FileSearchOperation;
use App\Models\RunFileSearch;
use App\Models\RunFileSearchDocument;
use App\Models\User;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FileSearchFixtures as Fixtures;

beforeEach(function () {
    Storage::fake('documents', ['throw' => true]);
    Bus::fake();
});

test('local associations preserve snapshots queued run and originals without remote work', function () {
    $preparation = Fixtures::preparation();
    $run = $preparation->run;
    expect($preparation->preparation_status)->toBe(FileSearchPreparationStatus::Pending)
        ->and($preparation->cleanup_status)->toBe(FileSearchCleanupStatus::NotRequested)
        ->and($run->fileSearch->is($preparation))->toBeTrue()
        ->and($run->status)->toBe(AnalysisRunStatus::Queued)->and($run->started_at)->toBeNull()
        ->and($preparation->documents()->count())->toBe(5)->and($preparation->operations()->count())->toBe(0);
    foreach ($preparation->documents as $document) {
        expect($document->status)->toBe(FileSearchDocumentStatus::Pending)
            ->and($document->runDocument->fileSearch->is($document))->toBeTrue()
            ->and($document->preparation->is($preparation))->toBeTrue();
        Storage::disk('documents')->assertExists($document->runDocument->document->private_path);
    }
    expect(fn () => app(DeleteDocument::class)->handle($run->project->user, $run->project, $run->runDocuments->first()->document))->toThrow(DocumentOperationFailed::class);
    expect(fn () => app(DeleteProject::class)->handle($run->project->user, $run->project))->toThrow(DocumentOperationFailed::class);
    Bus::assertNothingDispatched();
    Http::assertNothingSent();
});

test('all internal models guard mass assignment identities deletion and serialization', function () {
    $preparation = Fixtures::preparation();
    $document = $preparation->documents()->first();
    $intent = Fixtures::intent($preparation);
    foreach ([$preparation, $document, $intent] as $model) {
        expect(fn () => $model->fill(['run_id' => 999]))->toThrow(MassAssignmentException::class);
        expect(fn () => $model->delete())->toThrow(LogicException::class);
        expect($model->toArray())->not->toHaveKeys(['correlation_key', 'remote_store_name', 'remote_resource_name', 'request_fingerprint']);
    }
    foreach ([$preparation, $document] as $model) {
        $model->run_id = 999;
        expect(fn () => $model->save())->toThrow(LogicException::class);
    }
    $intent->error_code = 'changed';
    expect(fn () => $intent->save())->toThrow(LogicException::class);
});

test('operation observations retain intention uncertainty and final result as separate rows', function () {
    $preparation = Fixtures::preparation();
    $intent = Fixtures::intent($preparation, $preparation->documents()->first()->run_document_id);
    $before = $intent->fresh()->getAttributes();
    Fixtures::observe($intent, FileSearchOperationState::Dispatched);
    $uncertain = Fixtures::observe($intent, FileSearchOperationState::Uncertain);
    Fixtures::observe($intent, FileSearchOperationState::AwaitingRemote);
    Fixtures::observe($intent, FileSearchOperationState::Uncertain);
    $confirmed = Fixtures::observe($intent, FileSearchOperationState::Confirmed);
    expect($intent->fresh()->getAttributes())->toBe($before)
        ->and($intent->observations()->count())->toBe(5)
        ->and($uncertain->fresh()->state)->toBe(FileSearchOperationState::Uncertain)
        ->and($confirmed->intent->is($intent))->toBeTrue()
        ->and($intent->document->operations()->count())->toBe(6)
        ->and($preparation->operations()->count())->toBe(6)
        ->and($confirmed->getAttribute('reported_tokens'))->toBeNull()
        ->and($confirmed->getAttribute('estimated_usd'))->toBeNull();
    expect(fn () => Fixtures::observe($intent, FileSearchOperationState::Rejected))->toThrow(LogicException::class);
    expect(fn () => Fixtures::observe($uncertain, FileSearchOperationState::Confirmed))->toThrow(LogicException::class);
});

test('state matrices remain independent and reject direct shortcuts', function () {
    $preparation = Fixtures::preparation();
    $preparation->preparation_status = FileSearchPreparationStatus::Ready;
    expect(fn () => $preparation->save())->toThrow(LogicException::class);
    $document = $preparation->documents()->first();
    $document->status = FileSearchDocumentStatus::Active;
    expect(fn () => $document->save())->toThrow(LogicException::class);
    $preparation = $preparation->fresh();
    $preparation->cleanup_status = FileSearchCleanupStatus::Completed;
    expect(fn () => $preparation->save())->toThrow(LogicException::class);
    expect($preparation->run->fresh()->status)->toBe(AnalysisRunStatus::Queued);
});

test('local active documents and closed intents alone cannot establish readiness', function () {
    $preparation = Fixtures::preparation();
    $preparation->remote_store_name = 'fileSearchStores/synthetic-store';
    $preparation->preparation_status = FileSearchPreparationStatus::Preparing;
    $preparation->save();
    $preparation->preparation_status = FileSearchPreparationStatus::Indexing;
    $preparation->save();
    $preparation->preparation_status = FileSearchPreparationStatus::Ready;
    $preparation->ready_at = now();
    expect(fn () => $preparation->save())->toThrow(LogicException::class);
    foreach ($preparation->documents as $document) {
        $document->status = FileSearchDocumentStatus::Uploading;
        $document->save();
        $document->status = FileSearchDocumentStatus::Indexing;
        $document->remote_store_name = $preparation->remote_store_name;
        $document->remote_operation_name = $preparation->remote_store_name.'/upload/operations/op'.$document->run_document_id;
        $document->save();
        $document->status = FileSearchDocumentStatus::Active;
        $document->provider_state = 'STATE_ACTIVE';
        $document->remote_document_name = $preparation->remote_store_name.'/documents/doc'.$document->run_document_id;
        $document->active_at = now();
        $document->save();
    }
    $intent = Fixtures::intent($preparation);
    expect(fn () => $preparation->save())->toThrow(LogicException::class);
    Fixtures::observe($intent, FileSearchOperationState::Dispatched);
    Fixtures::observe($intent, FileSearchOperationState::Confirmed);
    $preparation->ready_at = now();
    expect(fn () => $preparation->save())->toThrow(LogicException::class);
    expect($preparation->fresh()->preparation_status)->toBe(FileSearchPreparationStatus::Indexing)
        ->and($preparation->run->fresh()->status)->toBe(AnalysisRunStatus::Queued)
        ->and($preparation->run->fresh()->started_at)->toBeNull();
    $document->remote_document_name = $preparation->remote_store_name.'/documents/replacement';
    expect(fn () => $document->save())->toThrow(LogicException::class);
    Http::assertNothingSent();
});

test('policies derive ownership hide foreign resources and deny remote or internal modifications', function () {
    $preparation = Fixtures::preparation();
    $owner = $preparation->run->project->user;
    $other = User::factory()->create();
    foreach ([$preparation, $preparation->documents()->first(), Fixtures::intent($preparation)] as $model) {
        expect(Gate::forUser($owner)->allows('view', $model))->toBeTrue()
            ->and(Gate::forUser($other)->inspect('view', $model)->status())->toBe(404);
        foreach (['update', 'delete'] as $ability) {
            expect(Gate::forUser($owner)->allows($ability, $model))->toBeFalse()
                ->and(Gate::forUser($other)->inspect($ability, $model)->status())->toBe(404);
        }
        expect(Gate::allows('view', $model))->toBeFalse();
    }
    expect(Gate::forUser($owner)->allows('create', [RunFileSearch::class, $preparation->run]))->toBeTrue()
        ->and(Gate::forUser($other)->inspect('create', [RunFileSearch::class, $preparation->run])->status())->toBe(404);
    foreach (['prepare', 'resume', 'cleanup'] as $ability) {
        expect(Gate::forUser($owner)->allows($ability, $preparation))->toBeFalse()
            ->and(Gate::forUser($other)->inspect($ability, $preparation)->status())->toBe(404);
    }
    expect(Gate::forUser($owner)->allows('create', [RunFileSearchDocument::class, $preparation]))->toBeFalse()
        ->and(Gate::forUser($owner)->allows('create', [FileSearchOperation::class, $preparation]))->toBeFalse();
    DB::table('projects')->where('id', $preparation->run->project_id)->update(['status' => 'deleting']);
    $preparation = $preparation->fresh();
    expect(Gate::forUser($owner)->allows('create', [RunFileSearch::class, $preparation->run]))->toBeFalse();
});

test('cleanup metadata can advance after a terminal scientific run without changing its history', function () {
    $preparation = Fixtures::preparation();
    $run = $preparation->run;
    $run->transitionTo(AnalysisRunStatus::Cancelled);
    $run->save();
    $before = $run->fresh()->getAttributes();
    foreach ([FileSearchCleanupStatus::Pending, FileSearchCleanupStatus::Running, FileSearchCleanupStatus::Completed] as $status) {
        $preparation->cleanup_status = $status;
        if ($status === FileSearchCleanupStatus::Completed) {
            $preparation->cleaned_at = now();
        }
        $preparation->save();
    }
    expect($run->fresh()->getAttributes())->toBe($before)
        ->and($preparation->fresh()->cleanup_status)->toBe(FileSearchCleanupStatus::Completed);
    $preparation->cleanup_status = FileSearchCleanupStatus::Running;
    expect(fn () => $preparation->save())->toThrow(LogicException::class);
    Http::assertNothingSent();
});
