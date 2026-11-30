<?php

use App\Actions\RequestScientificProcessing;
use App\Enums\AnalysisRunStatus;
use App\Jobs\AdvanceScientificProcessing;
use App\Models\AnalysisRun;
use App\Models\Document;
use App\Models\Project;
use App\Models\RunScientificProcessing;
use App\Models\RunStage;
use App\Models\User;
use App\Services\Analysis\AnalysisPresentation;
use App\Services\Analysis\ScientificProcessing;
use App\Services\FileSearch\OperationalPolicy;
use App\Services\Operations\SupervisedTrialRuntime;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\AnalysisRunFixtures as Fixtures;
use Tests\Support\ScientificFixtures;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(DatabaseMigrations::class);

beforeEach(function () {
    Storage::fake('documents', ['throw' => true]);
    Storage::fake('scientific_products', ['throw' => true]);
    Bus::fake();
});

function interfaceProfile(): void
{
    config(['gemini.allow_real' => false, 'file_search.allow_real' => false,
        'file_search.provider_project_key' => 'projects/123456789012',
        'file_search.operational_policy' => OperationalPolicy::inventorySimulation()]);
    Http::fake();
}

function interfaceAdvance(AnalysisRun $run, int $count): void
{
    for ($i = 0; $i < $count; $i++) {
        $processing = RunScientificProcessing::query()->findOrFail($run->id);
        (new AdvanceScientificProcessing($run->id, $processing->generation))->handle(app(ScientificProcessing::class));
    }
}

test('interface start persists one admission and repeated requests reuse it without new jobs', function () {
    interfaceProfile();
    $project = Fixtures::project();
    $input = ['documents' => Fixtures::ids($project), 'idempotency_key' => (string) Str::uuid()];
    $url = route('projects.analyses.store', $project);
    $response = $this->actingAs($project->user)->post($url, $input);
    $response->assertSessionHasNoErrors();
    $run = AnalysisRun::query()->sole();
    $response->assertRedirect(route('projects.analyses.show', [$project, $run]));
    $this->post($url, $input)->assertRedirect(route('projects.analyses.show', [$project, $run]));
    expect(AnalysisRun::count())->toBe(1)->and(RunScientificProcessing::count())->toBe(1)
        ->and(RunStage::count())->toBe(15)->and($run->status)->toBe(AnalysisRunStatus::Queued);
    Bus::assertDispatchedTimes(AdvanceScientificProcessing::class, 1);
    Http::assertNothingSent();
    $changed = $input;
    $changed['documents'] = array_reverse($input['documents']);
    $this->post($url, $changed)->assertSessionHasErrors('idempotency_key');
    expect(AnalysisRun::count())->toBe(1);
});

test('interface rejects missing topic too few repeated foreign or unstored documents', function () {
    interfaceProfile();
    $project = Fixtures::project();
    $this->actingAs($project->user);
    $input = ['documents' => Fixtures::ids($project), 'idempotency_key' => (string) Str::uuid()];
    $url = route('projects.analyses.store', $project);
    $this->post($url, [...$input, 'documents' => array_slice($input['documents'], 0, 4)])->assertSessionHasErrors('documents');
    $this->post($url, [...$input, 'documents' => array_fill(0, 5, $input['documents'][0])])->assertSessionHasErrors();
    $foreign = Fixtures::document(Project::factory()->create());
    $this->post($url, [...$input, 'documents' => [...array_slice($input['documents'], 0, 4), $foreign->id]])->assertSessionHasErrors('documents');
    $project->update(['research_topic' => null]);
    $this->post($url, $input)->assertSessionHasErrors('topic');
    $project->update(['research_topic' => 'Tema válido']);
    $failed = Document::factory()->for($project)->create(['status' => 'upload_failed']);
    $this->post($url, [...$input, 'documents' => [...array_slice($input['documents'], 0, 4), $failed->id]])->assertSessionHasErrors('documents');
    expect(AnalysisRun::count())->toBe(0);
    Bus::assertNothingDispatched();
    Http::assertNothingSent();
});

test('closed provider and production reject start without creating snapshots or dispatching', function () {
    $project = Fixtures::project();
    $this->actingAs($project->user);
    $input = ['documents' => Fixtures::ids($project), 'idempotency_key' => (string) Str::uuid()];
    $this->post(route('projects.analyses.store', $project), $input)->assertSessionHasErrors('analysis');
    interfaceProfile();
    $this->app->instance('env', 'production');
    try {
        expect(AnalysisPresentation::canStart())->toBeFalse();
    } finally {
        $this->app->instance('env', 'testing');
    }
    expect(AnalysisRun::count())->toBe(0);
    Bus::assertNothingDispatched();
    Http::assertNothingSent();
});

test('interface scope and owner protect progress start and all download formats', function () {
    $project = Fixtures::project();
    $run = Fixtures::run($project);
    $otherProject = Project::factory()->for($project->user)->create();
    $this->actingAs($project->user);
    $this->get(route('projects.analyses.show', [$otherProject, $run]))->assertNotFound();
    $this->post(route('projects.analyses.start', [$otherProject, $run]))->assertNotFound();
    $this->actingAs(User::factory()->create());
    $this->get(route('projects.analyses.show', [$project, $run]))->assertNotFound();
    $this->post(route('projects.analyses.start', [$project, $run]))->assertNotFound();
    $this->post(route('projects.analyses.store', $project), [])->assertNotFound();
    foreach (['docx', 'html', 'json'] as $format) {
        $this->get(route('projects.analyses.download', [$project, $run, $format]))->assertNotFound();
        $this->actingAs($project->user)->get(route('projects.analyses.download', [$otherProject, $run, $format]))->assertNotFound();
        $this->actingAs(User::factory()->create());
    }
    Http::assertNothingSent();
});

test('progress recovers persisted partial and final results with offline authorized downloads', function () {
    [$run] = ScientificFixtures::ready();
    $project = $run->project;
    $owner = $project->user;
    $this->actingAs($owner);
    $this->post(route('projects.analyses.start', [$project, $run]))->assertRedirect();
    $this->post(route('projects.analyses.start', [$project, $run]))->assertRedirect();
    Bus::assertDispatchedTimes(AdvanceScientificProcessing::class, 1);
    interfaceAdvance($run, 2);
    $url = route('projects.analyses.show', [$project, $run]);
    $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->component('analyses/Show')
        ->where('analysis.completed_units', 2)->where('analysis.total_units', 15)
        ->where('results.availability', 'partial')->where('results.docx_available', false)
        ->where('results.scientifically_approved', false)->missing('analysis.snapshot')->missing('analysis.lease_token'));
    $this->get(route('projects.analyses.download', [$project, $run, 'docx']))->assertStatus(409);
    $this->get(route('projects.analyses.download', [$project, $run, 'json']))->assertOk()->assertJsonPath('availability', 'partial');
    interfaceAdvance($run, 13);
    Http::assertSentCount(15);
    Http::fake();
    SupervisedTrialRuntime::closeDefaults();
    app()->instance('env', 'production');
    try {
        expect(config('file_search.provider_project_key'))->toBeNull()
            ->and(config('file_search.operational_policy.max_requests_per_window'))->toBe(0)
            ->and(AnalysisPresentation::canStart())->toBeFalse();
        $this->get($url)->assertInertia(fn (Assert $page) => $page->where('analysis.status', 'completed')
            ->where('analysis.completed_units', 15)->where('results.availability', 'technically_complete')
            ->where('results.docx_available', true)->where('canStart', false));
        foreach (['docx', 'html', 'json'] as $format) {
            $response = $this->get(route('projects.analyses.download', [$project, $run, $format]));
            $response->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
            expect($response->headers->get('Content-Disposition'))->toStartWith('attachment;');
        }
        Http::assertNothingSent();
        expect(RunStage::query()->where('run_id', $run->id)->where('state', 'completed')->count())->toBe(15);
    } finally {
        app()->instance('env', 'testing');
    }
});

test('tampered results fail closed in the interface and downloads', function () {
    [$run] = ScientificFixtures::ready();
    app(RequestScientificProcessing::class)->handle($run->project->user, $run, config('gemini.model'));
    interfaceAdvance($run, 2);
    DB::table('run_stages')->where('run_id', $run->id)->where('stage', 'P1')->where('state', 'completed')->update(['result_sha256' => str_repeat('0', 64)]);
    $this->actingAs($run->project->user)->get(route('projects.analyses.show', [$run->project, $run]))
        ->assertOk()->assertInertia(fn (Assert $page) => $page->where('results', null)->where('resultError', fn ($value) => is_string($value)));
    $this->get(route('projects.analyses.download', [$run->project, $run, 'json']))->assertStatus(409);
});

test('status polling is read only and downloads reuse the verified generation for each source', function () {
    [$run] = ScientificFixtures::ready();
    $owner = $run->project->user;
    app(RequestScientificProcessing::class)->handle($owner, $run, config('gemini.model'));
    interfaceAdvance($run, 2);
    $this->actingAs($owner);
    $url = route('projects.analyses.show', [$run->project, $run]);
    $disk = Storage::disk('scientific_products');
    $files = fn () => collect($disk->allFiles())->sort()->mapWithKeys(fn ($path) => [$path => hash('sha256', $disk->get($path))])->all();
    $queries = function () use ($url): void {
        $page = $this->get($url)->assertOk();
        $this->get($url)->assertOk();
        $this->get($url, ['X-Inertia' => 'true', 'X-Inertia-Version' => $page->viewData('page')['version'], 'X-Inertia-Partial-Component' => 'analyses/Show', 'X-Inertia-Partial-Data' => 'analysis,results,resultError,canStart'])->assertOk();
    };
    $states = fn () => RunStage::query()->where('run_id', $run->id)->orderBy('id')->get()->map->getAttributes()->all();
    $before = $states();
    $dispatches = Bus::dispatched(AdvanceScientificProcessing::class)->count();
    $queries();
    expect($files())->toBe([])->and($states())->toBe($before)
        ->and(Bus::dispatched(AdvanceScientificProcessing::class)->count())->toBe($dispatches);
    Http::assertSentCount(2);
    $download = fn (string $format) => $this->get(route('projects.analyses.download', [$run->project, $run, $format]));
    $download('json')->assertOk()->assertJsonPath('availability', 'partial');
    $partial = $files();
    $download('html')->assertOk();
    $download('json')->assertOk();
    $queries();
    expect($files())->toBe($partial)->and($states())->toBe($before)
        ->and(count(array_filter(array_keys($partial), fn ($path) => str_ends_with($path, '/manifest.enc'))))->toBe(1);
    Http::assertSentCount(2);
    interfaceAdvance($run, 13);
    Http::assertSentCount(15);
    Http::fake();
    $before = $states();
    $dispatches = Bus::dispatched(AdvanceScientificProcessing::class)->count();
    $queries();
    expect($files())->toBe($partial);
    $download('json')->assertOk()->assertJsonPath('availability', 'technically_complete');
    $complete = $files();
    expect(count(array_filter(array_keys($complete), fn ($path) => str_ends_with($path, '/manifest.enc'))))->toBe(2);
    foreach (['html', 'docx', 'json'] as $format) {
        $download($format)->assertOk();
    }
    $queries();
    expect($files())->toBe($complete)->and($states())->toBe($before)
        ->and(Bus::dispatched(AdvanceScientificProcessing::class)->count())->toBe($dispatches);
    Http::assertNothingSent();
});

test('production interface reads a CLI admitted run without opening web processing', function () {
    [$run] = ScientificFixtures::ready();
    $owner = $run->project->user;
    app(RequestScientificProcessing::class)->handle($owner, $run, config('gemini.model'));
    interfaceAdvance($run, 2);
    Http::fake();
    $this->actingAs($owner);
    app()->instance('env', 'production');
    try {
        $this->get(route('projects.analyses.show', [$run->project, $run]))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('analyses/Show')
                ->where('analysis.id', $run->id)->where('canStart', false)
                ->where('results.availability', 'partial')->where('results.simulation_only', true));
        foreach (['html', 'json'] as $format) {
            $this->get(route('projects.analyses.download', [$run->project, $run, $format]))->assertOk();
        }
        $this->withSession(['_token' => 'synthetic-csrf-token'])
            ->post(route('projects.analyses.start', [$run->project, $run]), ['_token' => 'synthetic-csrf-token'])
            ->assertSessionHasErrors('analysis');
        expect(AnalysisPresentation::canStart())->toBeFalse();
        Http::assertNothingSent();
    } finally {
        app()->instance('env', 'testing');
    }
});
