<?php

use App\Enums\DocumentStatus;
use App\Models\Document;
use App\Models\User;
use App\Support\BibliographicMetadata;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

test('owner can save edit and clear optional bibliography through the document view', function () {
    $document = Document::factory()->create();
    $url = route('projects.documents.bibliography', [$document->project, $document]);
    $this->actingAs($document->project->user);
    $metadata = ['title' => 'Título ficticio <sin verificar>', 'authors' => ['Ana de la Cruz', 'Institución ficticia'],
        'year' => 2026, 'journal' => null, 'doi' => '10.1234/ejemplo-ficticio'];
    $this->patch($url, ['bibliographic_metadata' => $metadata])->assertSessionHasNoErrors()->assertRedirect();
    expect($document->fresh()->bibliographic_metadata)->toEqual($metadata);
    $this->get(route('projects.show', $document->project))->assertInertia(fn (Assert $page) => $page
        ->component('projects/Show')->where('documents.0.bibliographic_metadata', $metadata)
        ->where('documents.0.can_edit_bibliography', true));
    $this->patch($url, ['bibliographic_metadata' => ['year' => 2025]])->assertSessionHasNoErrors();
    expect($document->fresh()->bibliographic_metadata)->toEqual(BibliographicMetadata::validate(['year' => 2025]));
    $this->patch($url, ['bibliographic_metadata' => null])->assertSessionHasNoErrors();
    expect($document->fresh()->bibliographic_metadata)->toBeNull();
    Http::assertNothingSent();
});

test('bibliography routes hide other owners and cross-project document IDs', function () {
    $document = Document::factory()->create();
    $other = Document::factory()->create();
    $this->actingAs(User::factory()->create())->patch(route('projects.documents.bibliography', [$document->project, $document]),
        ['bibliographic_metadata' => ['title' => 'Intrusión']])->assertNotFound();
    $this->actingAs($document->project->user)->patch(route('projects.documents.bibliography', [$document->project, $other]),
        ['bibliographic_metadata' => null])->assertNotFound();
    expect($document->fresh()->bibliographic_metadata)->toBeNull();
});

test('bibliography rejects invalid structures without changing saved data', function (mixed $metadata) {
    $document = Document::factory()->create(['bibliographic_metadata' => ['title' => 'Conservar']]);
    $before = $document->bibliographic_metadata;
    $this->actingAs($document->project->user)->patchJson(
        route('projects.documents.bibliography', [$document->project, $document]),
        ['bibliographic_metadata' => $metadata])->assertUnprocessable();
    expect($document->fresh()->bibliographic_metadata)->toEqual($before);
})->with([
    'scalar' => ['text'], 'list' => [[['title' => 'x']]], 'unknown field' => [['verified' => true]],
    'authors scalar' => [['authors' => 'Autor']], 'authors null' => [['authors' => null]],
    'author object' => [['authors' => [['name' => 'Autor']]]], 'empty author' => [['authors' => ['']]],
    'year text' => [['year' => '2020']], 'year fraction' => [['year' => 2020.5]],
    'bad DOI' => [['doi' => 'https://example.test']], 'control' => [['title' => "a\x01b"]],
]);

test('bibliography respects document lifecycle', function () {
    $document = Document::factory()->create();
    $this->actingAs($document->project->user);
    $url = route('projects.documents.bibliography', [$document->project, $document]);

    $document->transitionTo(DocumentStatus::Deleting);
    $document->save();
    $this->patch($url, ['bibliographic_metadata' => ['title' => 'No']])->assertForbidden();
});
