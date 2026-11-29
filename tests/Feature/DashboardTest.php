<?php

use App\Models\Project;
use App\Models\User;
use Inertia\Testing\AssertableInertia;

test('guests are redirected to the login page', function () {
    $response = $this->get(route('dashboard'));
    $response->assertRedirect(route('login'));
});

test('authenticated users can visit the dashboard', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $response = $this->get(route('dashboard'));
    $response->assertOk();
});

test('home redirects according to authentication and dashboard isolates owner data', function () {
    $this->get(route('home'))->assertRedirect(route('login'));
    $owner = User::factory()->create();
    Project::factory()->create();
    Project::factory()->for($owner)->create(['title' => 'Mi proyecto']);
    $this->actingAs($owner)->get(route('home'))->assertRedirect(route('dashboard'));
    $this->get(route('dashboard'))->assertInertia(fn (AssertableInertia $page) => $page
        ->component('Dashboard')->where('summary.projects', 1)->where('summary.documents', 0)
        ->has('recentProjects', 1)->where('recentProjects.0.title', 'Mi proyecto'));
});
