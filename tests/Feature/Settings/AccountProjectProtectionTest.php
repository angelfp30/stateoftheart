<?php

use App\Models\Project;
use App\Models\User;

test('accounts retaining projects cannot be deleted and remain authenticated', function (string $status) {
    $user = User::factory()->create();
    $project = Project::factory()->for($user)->create(['status' => $status]);
    $response = $this->actingAs($user)->from(route('profile.edit'))
        ->delete(route('profile.destroy'), ['password' => 'password']);
    $response->assertRedirect(route('profile.edit'))->assertSessionHasErrors('projects');
    $this->assertAuthenticatedAs($user);
    expect($user->fresh())->not->toBeNull()
        ->and($project->fresh())->not->toBeNull();
})->with(['draft', 'deleting', 'deletion_failed']);

test('only the accounts own projects prevent deletion', function () {
    Project::factory()->create();
    $user = User::factory()->create();
    $this->actingAs($user)->delete(route('profile.destroy'), ['password' => 'password'])
        ->assertSessionHasNoErrors()->assertRedirect(route('home'));
    $this->assertGuest();
    expect($user->fresh())->toBeNull();
});
