<?php

use App\Models\AnalysisRun;
use App\Models\RunFileSearch;
use App\Models\RunScientificProcessing;
use App\Models\User;
use App\Services\FileSearch\FileSearchTrial;
use App\Services\FileSearch\FileSearchTrialAuthorization;
use App\Services\Operations\SupervisedTrialPacket as Packet;
use App\Services\Operations\SupervisedTrialRuntime;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\AnalysisRunFixtures;
use Tests\Support\SupervisedTrialFixtures as F;

beforeEach(function () {
    Storage::fake('documents');
    Storage::fake('local');
    Storage::fake('scientific_products');
    $this->directory = storage_path('app/private/supervised-test-'.Str::uuid());
    mkdir($this->directory, 0700, true);
});
afterEach(function () {
    foreach (glob($this->directory.'/*') ?: [] as $file) {
        unlink($file);
    }
    rmdir($this->directory);
});

it('exports canonical seven PDF inputs signs fictitiously and observes without admission or HTTP', function () {
    $project = AnalysisRunFixtures::project(7);
    $bytes = (int) $project->documents()->sum('size');
    file_put_contents($this->directory.'/plan.json', Packet::json(F::plan($bytes)));
    $key = (string) Str::uuid();
    $exit = Artisan::call('file-search:trial-packet', ['project' => $project->id, '--owner' => $project->user_id,
        '--document' => AnalysisRunFixtures::ids($project), '--key' => $key, '--plan' => $this->directory.'/plan.json',
        '--out' => $this->directory.'/packet.json', '--release-sha' => str_repeat('a', 40), '--fixture' => true]);
    $this->assertSame(0, $exit, Artisan::output());
    $packet = Packet::read($this->directory.'/packet.json');
    $run = AnalysisRun::query()->where('idempotency_key', $key)->firstOrFail();
    expect($packet['manifest']['input_fingerprint'])->toBe($run->input_fingerprint)->and($packet['manifest']['run_id'])->toBe($run->id)
        ->and(Packet::validate($packet, new DateTimeImmutable('now'), true)['corpus_bytes'])->toBe($bytes)
        ->and($run->fileSearch)->toBeNull()->and(RunScientificProcessing::query()->count())->toBe(0)
        ->and(DB::table('jobs')->count())->toBe(0);
    [$private, $public, $password] = F::keys();
    $signed = Packet::sign($packet, $private, $password, $public, F::approval($packet), true);
    $signedBytes = Packet::json($signed);
    $hash = hash('sha256', $signedBytes);
    file_put_contents($this->directory.'/signed.json', $signedBytes);
    file_put_contents($this->directory.'/state.jsonl', Packet::json(['authorization' => $hash, 'sequence' => 0, 'phase' => 'preparation', 'used' => [], 'last_end' => null])."\n");
    $verifier = FileSearchTrialAuthorization::forTesting($this->directory.'/signed.json', $public, $hash, $this->directory.'/state.jsonl');
    expect($verifier->manifest())->toBe($packet['manifest']);
    config(['file_search.provider_project_key' => $packet['manifest']['provider_project_key'],
        'file_search.operational_policy' => $packet['manifest']['policy'], 'file_search.profile' => $packet['manifest']['profile']]);
    app(FileSearchTrial::class)->attachAuthorization($verifier, 'stateoftheart-worker');
    expect(app(FileSearchTrial::class)->runId())->toBe($run->id);
    // Observer is unscoped: no attached permission, provider config or credential.
    app()->instance(FileSearchTrial::class, new FileSearchTrial);
    SupervisedTrialRuntime::closeDefaults();
    expect(config('file_search.provider_project_key'))->toBeNull()
        ->and(config('file_search.operational_policy.max_requests_per_window'))->toBe(0);
    $args = ['packet' => $this->directory.'/packet.json', '--sha256' => hash('sha256', Packet::json($packet))];
    $this->artisan('file-search:trial-observe', $args)->expectsOutputToContain('"checkpoint":"prepared"')->assertSuccessful();
    $this->artisan('file-search:trial-observe', ['packet' => $args['packet'], '--sha256' => str_repeat('0', 64)])
        ->expectsOutputToContain('"checkpoint":"halt"')->assertFailed();
    // Existing immutable output is not silently replaced with a fresh issued_at.
    $this->artisan('file-search:trial-packet', ['project' => $project->id, '--owner' => $project->user_id,
        '--document' => AnalysisRunFixtures::ids($project), '--key' => $key, '--plan' => $this->directory.'/plan.json',
        '--out' => $this->directory.'/packet.json', '--release-sha' => str_repeat('a', 40), '--fixture' => true])->assertFailed();
    expect(AnalysisRun::query()->count())->toBe(1)->and(FileSearchTrialAuthorization::operationallyApproved())->toBeTrue()->and(config('file_search.allow_real'))->toBeFalse();
    $p = new RunFileSearch;
    $p->forceFill(['run_id' => $run->id, 'correlation_key' => (string) Str::uuid()])->save();
    $this->artisan('file-search:trial-packet', ['project' => $project->id, '--owner' => $project->user_id,
        '--document' => AnalysisRunFixtures::ids($project), '--key' => (string) Str::uuid(), '--plan' => $this->directory.'/plan.json',
        '--out' => $this->directory.'/another.json', '--release-sha' => str_repeat('a', 40), '--fixture' => true])->assertFailed();
    expect(AnalysisRun::query()->count())->toBe(1)->and(file_exists($this->directory.'/another.json'))->toBeFalse();
    // Deliberately inconsistent testing state must never be reported as closed without cuts.
    DB::table('run_file_search')->where('run_id', $run->id)->update(['cleanup_status' => 'completed', 'cleaned_at' => DB::raw('clock_timestamp()'), 'updated_at' => DB::raw('clock_timestamp()')]);
    $this->artisan('file-search:trial-observe', $args)->expectsOutputToContain('"checkpoint":"halt"')->assertFailed();
    Http::assertNothingSent();
});

it('refuses a wrong owner and never creates a packet or an admission', function () {
    $project = AnalysisRunFixtures::project(7);
    $other = User::factory()->create();
    file_put_contents($this->directory.'/plan.json', Packet::json(F::plan(1000000)));
    $this->artisan('file-search:trial-packet', ['project' => $project->id, '--owner' => $other->id,
        '--document' => AnalysisRunFixtures::ids($project), '--key' => (string) Str::uuid(), '--plan' => $this->directory.'/plan.json',
        '--out' => $this->directory.'/packet.json', '--release-sha' => str_repeat('a', 40), '--fixture' => true])->assertFailed();
    expect(file_exists($this->directory.'/packet.json'))->toBeFalse()->and(AnalysisRun::query()->count())->toBe(0);
    Http::assertNothingSent();
});

it('refuses an incomplete plan before creating the time-bound run', function () {
    $project = AnalysisRunFixtures::project(7);
    copy(base_path('tools/trial-plan.example.json'), $this->directory.'/plan.json');
    $this->artisan('file-search:trial-packet', ['project' => $project->id, '--owner' => $project->user_id,
        '--document' => AnalysisRunFixtures::ids($project), '--key' => (string) Str::uuid(), '--plan' => $this->directory.'/plan.json',
        '--out' => $this->directory.'/packet.json', '--release-sha' => str_repeat('a', 40), '--fixture' => true])->assertFailed();
    expect(AnalysisRun::query()->count())->toBe(0)->and(file_exists($this->directory.'/packet.json'))->toBeFalse();
    Http::assertNothingSent();
});
