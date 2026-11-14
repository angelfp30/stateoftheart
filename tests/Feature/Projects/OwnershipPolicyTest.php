<?php

use App\Enums\ProjectStatus;
use App\Models\Document;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

test('project and document policies enforce resource ownership with hidden foreign resources', function () {
    $document = Document::factory()->create();
    $project = $document->project;
    $owner = $project->user;
    $other = User::factory()->create();
    foreach (['view', 'update', 'delete', 'uploadDocument'] as $ability) {
        expect(Gate::forUser($owner)->inspect($ability, $project)->allowed())->toBeTrue()
            ->and(Gate::forUser($other)->inspect($ability, $project)->status())->toBe(404);
    }
    foreach (['view', 'download', 'delete'] as $ability) {
        expect(Gate::forUser($owner)->inspect($ability, $document)->allowed())->toBeTrue()
            ->and(Gate::forUser($other)->inspect($ability, $document)->status())->toBe(404);
    }
    expect(Gate::forUser($owner)->allows('create', [Document::class, $project]))->toBeTrue()
        ->and(Gate::forUser($other)->inspect('create', [Document::class, $project])->status())->toBe(404)
        ->and(Gate::forUser($owner)->allows('update', $document))->toBeFalse()
        ->and(Gate::forUser($other)->inspect('update', $document)->status())->toBe(404);
});

test('scoped queries isolate projects and documents without global authentication scopes', function () {
    $first = Document::factory()->create();
    $second = Document::factory()->create();
    $owner = $first->project->user;
    expect(Project::query()->ownedBy($owner)->pluck('id')->all())->toBe([$first->project_id])
        ->and(Document::query()->ownedBy($owner)->pluck('id')->all())->toBe([$first->id])
        ->and(Document::query()->ownedBy($owner)->whereKey($second->id)->exists())->toBeFalse();
});

test('deleting projects cannot be edited or receive documents and unpublished files cannot be downloaded', function () {
    $project = Project::factory()->create(['status' => ProjectStatus::Deleting]);
    $owner = $project->user;
    $document = Document::factory()->uploading()->for($project)->create();
    expect(Gate::forUser($owner)->allows('view', $project))->toBeTrue()
        ->and(Gate::forUser($owner)->allows('update', $project))->toBeFalse()
        ->and(Gate::forUser($owner)->allows('uploadDocument', $project))->toBeFalse()
        ->and(Gate::forUser($owner)->allows('download', $document))->toBeFalse()
        ->and(Gate::forUser($owner)->allows('delete', $project))->toBeTrue();
});

test('a guest cannot access project or document capabilities', function () {
    $document = Document::factory()->create();
    auth()->logout();
    expect(Gate::allows('view', $document))->toBeFalse()
        ->and(Gate::allows('view', $document->project))->toBeFalse()
        ->and(Gate::allows('create', Project::class))->toBeFalse();
});
