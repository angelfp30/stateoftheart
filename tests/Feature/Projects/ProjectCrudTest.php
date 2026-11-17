<?php

use App\Enums\DocumentStatus;
use App\Enums\ProjectStatus;
use App\Models\Document;
use App\Models\Project;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

test('project pages require authentication and verified email', function () {
    $project = Project::factory()->create();
    foreach (['projects.index', 'projects.create', 'projects.show', 'projects.edit'] as $route) {
        $this->get(route($route, str_contains($route, 'show') || str_contains($route, 'edit') ? $project : []))
            ->assertRedirect(route('login'));
    }
    $this->post(route('projects.store'), ['title' => 'Guest'])->assertRedirect(route('login'));
    $this->patch(route('projects.update', $project), ['title' => 'Guest'])->assertRedirect(route('login'));
    $this->delete(route('projects.destroy', $project), ['confirmed' => true])->assertRedirect(route('login'));

    $user = User::factory()->unverified()->create();
    $this->actingAs($user)->get(route('projects.index'))->assertRedirect(route('verification.notice'));
    $this->post(route('projects.store'), ['title' => 'Unverified'])->assertRedirect(route('verification.notice'));
    expect(Project::where('user_id', $user->id)->exists())->toBeFalse();
});

test('the project list is paginated stable and contains only owned summaries', function () {
    $user = User::factory()->create();
    $projects = Project::factory()->for($user)->count(16)->create(['created_at' => now()]);
    Project::factory()->count(2)->create(['title' => 'Private other project']);
    $this->actingAs($user)->get(route('projects.index'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('projects/Index')
            ->where('projects.total', 16)->where('projects.per_page', 15)->has('projects.data', 15)
            ->where('projects.data.0.id', $projects->last()->id)
            ->missing('projects.data.0.user_id')->missing('projects.data.0.research_topic')
            ->where('canCreate', true));
    $this->get(route('projects.index', ['page' => 2]))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->has('projects.data', 1)
            ->where('projects.data.0.id', $projects->first()->id));
});

test('empty project lists and creation pages are available', function () {
    $this->actingAs(User::factory()->create())->get(route('projects.index'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('projects.total', 0)->has('projects.data', 0));
    $this->get(route('projects.create'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('projects/Create'));
});

test('projects can be created without a topic or documents', function (?string $topic) {
    $user = User::factory()->create();
    $payload = ['title' => '  Proyecto de curso  '];
    if ($topic !== null) {
        $payload['research_topic'] = $topic;
    }
    $response = $this->actingAs($user)->post(route('projects.store'), $payload)->assertSessionHasNoErrors();
    $project = $user->projects()->sole();
    $response->assertRedirect(route('projects.show', $project));
    expect($project->title)->toBe('Proyecto de curso')
        ->and($project->research_topic)->toBeNull()
        ->and($project->status)->toBe(ProjectStatus::Draft)
        ->and($project->documents()->count())->toBe(0);
})->with([null, '', '   ']);

test('project title and topic limits are validated on creation and update', function (array $payload, string $field) {
    $project = Project::factory()->create(['title' => 'Unchanged', 'research_topic' => null]);
    $this->actingAs($project->user)->post(route('projects.store'), $payload)->assertSessionHasErrors($field);
    $this->patch(route('projects.update', $project), $payload)->assertSessionHasErrors($field);
    expect($project->fresh()->title)->toBe('Unchanged')
        ->and($project->fresh()->research_topic)->toBeNull()
        ->and($project->user->projects()->count())->toBe(1);
})->with([
    'missing title' => [[], 'title'],
    'blank title' => [['title' => '   '], 'title'],
    'unicode blank title' => [['title' => "\u{00A0}\u{2003}"], 'title'],
    'array title' => [['title' => ['Invalid']], 'title'],
    'too long title' => [['title' => str_repeat('x', 256)], 'title'],
    'array topic' => [['title' => 'Valid', 'research_topic' => ['Invalid']], 'research_topic'],
    'too long topic' => [['title' => 'Valid', 'research_topic' => str_repeat('x', 10001)], 'research_topic'],
]);

test('internal and unexpected payload attributes are rejected including null values', function (string $field, mixed $value) {
    $project = Project::factory()->create();
    $payload = ['title' => 'Changed', $field => $value];
    $this->actingAs($project->user)->post(route('projects.store'), $payload)->assertSessionHasErrors($field);
    $this->patch(route('projects.update', $project), $payload)->assertSessionHasErrors($field);
    expect($project->fresh()->title)->toBe($project->title)
        ->and($project->user->projects()->count())->toBe(1);
})->with([
    'owner' => ['user_id', 123],
    'identity' => ['id', 123],
    'status' => ['status', 'deleting'],
    'documents' => ['documents', []],
    'private path' => ['private_path', null],
    'hash' => ['sha256', str_repeat('a', 64)],
    'diagnostics' => ['text_diagnostic', 'recovered'],
]);

test('project details and editing expose only the required fields', function () {
    $document = Document::factory()->create();
    $project = $document->project;
    $this->actingAs($project->user)->get(route('projects.show', $project))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('projects/Show')
            ->where('project.id', $project->id)->where('project.documents_count', 1)
            ->where('canUpdate', true)->where('canDelete', true)
            ->missing('project.user_id')->missing('project.documents')->missing('project.private_path'));
    $this->get(route('projects.edit', $project))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('projects/Edit')
            ->has('project', 3)->where('project.title', $project->title));
});

test('titles and optional topics can be edited without a document minimum', function () {
    $project = Project::factory()->create();
    $this->actingAs($project->user)->patch(route('projects.update', $project), [
        'title' => str_repeat('á', 255), 'research_topic' => str_repeat('ñ', 10000),
    ])->assertSessionHasNoErrors()->assertRedirect(route('projects.show', $project));
    expect(mb_strlen($project->fresh()->research_topic))->toBe(10000)
        ->and($project->fresh()->title)->toBe(str_repeat('á', 255))
        ->and($project->fresh()->status)->toBe(ProjectStatus::Draft);
    $this->patch(route('projects.update', $project), ['title' => 'Updated', 'research_topic' => ' '])
        ->assertSessionHasNoErrors();
    expect($project->fresh()->research_topic)->toBeNull()
        ->and($project->documents()->count())->toBe(0);
});

test('editing projects with one to four documents remains allowed', function (int $count) {
    $project = Project::factory()->create();
    Document::factory()->for($project)->count($count)->create();
    $this->actingAs($project->user)->patch(route('projects.update', $project), ['title' => 'Still a draft'])
        ->assertSessionHasNoErrors()->assertRedirect(route('projects.show', $project));
    expect($project->documents()->count())->toBe($count);
})->with([1, 2, 3, 4]);

test('foreign and missing projects return not found before payload validation', function () {
    $project = Project::factory()->create();
    $this->actingAs(User::factory()->create());
    foreach ([$project->id, $project->id + 100000] as $id) {
        $this->get(route('projects.show', $id))->assertNotFound();
        $this->get(route('projects.edit', $id))->assertNotFound();
        $this->patch(route('projects.update', $id), [])->assertNotFound();
        $this->delete(route('projects.destroy', $id))->assertNotFound();
    }
    expect($project->fresh())->not->toBeNull();
});

test('projects being deleted remain readable but cannot be edited', function (ProjectStatus $status) {
    $project = Project::factory()->create(['status' => $status]);
    $this->actingAs($project->user)->get(route('projects.show', $project))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('canUpdate', false));
    $this->get(route('projects.edit', $project))->assertForbidden();
    $this->patch(route('projects.update', $project), ['title' => 'Blocked'])->assertForbidden();
    expect($project->fresh()->status)->toBe($status);
})->with([ProjectStatus::Deleting, ProjectStatus::DeletionFailed]);

test('empty projects can be deleted without changing the user session', function (ProjectStatus $status) {
    $project = Project::factory()->create(['status' => $status]);
    $user = $project->user;
    $this->actingAs($user)->delete(route('projects.destroy', $project), ['confirmed' => true])
        ->assertSessionHasNoErrors()->assertRedirect(route('projects.index'));
    $this->assertAuthenticatedAs($user);
    expect($project->fresh())->toBeNull();
})->with(ProjectStatus::cases());

test('unmanaged legacy document locations prevent physical project deletion', function (DocumentStatus $status) {
    $project = Project::factory()->create();
    $factory = Document::factory()->for($project);
    $document = ($status === DocumentStatus::Uploading ? $factory->uploading() : $factory)->create(['status' => $status]);
    $beforeProject = $project->fresh()->getAttributes();
    $beforeDocument = $document->fresh()->getAttributes();
    $this->actingAs($project->user)->from(route('projects.show', $project))
        ->delete(route('projects.destroy', $project), ['confirmed' => true])->assertRedirect(route('projects.show', $project))
        ->assertSessionHasErrors('project');
    expect($project->fresh())->not->toBeNull()->and($document->fresh()->getAttributes())->toBe($beforeDocument);
})->with(DocumentStatus::cases());

test('account deletion remains blocked until the last empty project is deleted', function () {
    $project = Project::factory()->create();
    $user = $project->user;
    $this->actingAs($user)->delete(route('profile.destroy'), ['password' => 'password'])->assertSessionHasErrors('projects');
    $this->assertAuthenticatedAs($user);
    $this->delete(route('projects.destroy', $project), ['confirmed' => true])->assertRedirect(route('projects.index'));
    $this->delete(route('profile.destroy'), ['password' => 'password'])->assertSessionHasNoErrors();
    $this->assertGuest();
    expect($user->fresh())->toBeNull();
});

test('invalid pagination inputs are rejected', function (mixed $page) {
    $this->actingAs(User::factory()->create())->get(route('projects.index', ['page' => $page]))
        ->assertSessionHasErrors('page');
})->with([0, -1, 'invalid', [[1]]]);
