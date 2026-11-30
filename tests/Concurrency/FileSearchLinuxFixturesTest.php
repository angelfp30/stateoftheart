<?php

use App\Actions\RecoverFileSearchDispatches;
use App\Actions\RequestFileSearchPreparation;
use App\Services\Analysis\AnalysisConfiguration;
use App\Services\Documents\DocumentFiles;
use App\Services\Documents\ProjectFileLock;
use App\Services\FileSearch\FileSearchAdmission;
use App\Services\FileSearch\FileSearchCoordinationException;
use App\Services\FileSearch\FileSearchDocumentClock;
use App\Services\FileSearch\FileSearchGateway;
use App\Services\FileSearch\FileSearchProviderLock;
use App\Services\FileSearch\FileSearchStoreCreation;
use App\Services\FileSearch\FileSearchTrial;
use App\Services\FileSearch\FileSearchTrialWorker;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FileSearchQueueSimulationClock;
use Tests\Support\FileSearchTrialFakeProvider;
use Tests\Support\InventorySimulationClock;
use Tests\TestCase;

require_once __DIR__.'/../Support/file_search_linux_fixtures.php';

pest()->extend(TestCase::class)->use(DatabaseMigrations::class);

beforeEach(fn () => linuxConfigureFixture());
afterEach(function () {
    Date::setTestNow(null);
    Carbon::setTestNow(null);
});

test('Linux operational fixtures reach genuine canonical checkpoints with fakes and preserve linked cuts', function (string $kind) {
    [$p, $authorization, $prefix, $descriptor] = linuxTrial();
    $scientific = $p->run->getAttributes();
    linuxTarget($p, $authorization, $descriptor, $kind);
    $fixture = json_decode(file_get_contents($descriptor), true, 32, JSON_THROW_ON_ERROR);
    expect($fixture['target_kind'])->toBe($kind)->and(config('file_search.allow_real'))->toBeFalse();
    if ($kind === 'start_upload') {
        expect($p->fresh()->remote_store_name)->toBe('fileSearchStores/synthetic-linux')
            ->and($p->documents()->where('status', 'pending')->count())->toBe(5);
    } else {
        expect(Storage::disk('local')->exists('private/file-search-trials/'.$p->run_id.'/cut-A.json'))->toBeTrue();
    }
    if ($kind === 'delete_store') {
        app(FileSearchTrialWorker::class)->within($authorization, 'synthetic-operator', function () use ($p) {
            $clock = app(FileSearchDocumentClock::class);
            expect($clock)->toBeInstanceOf(InventorySimulationClock::class);
            for ($i = 0; $i < 2; $i++) {
                linuxDue($p, $clock);
                app(FileSearchAdmission::class)->cleanup($p->run->project->user, $p->run_id, true, true);
            }
            $a = json_decode(Storage::disk('local')->get('private/file-search-trials/'.$p->run_id.'/cut-A.json'), true);
            $b = json_decode(Storage::disk('local')->get('private/file-search-trials/'.$p->run_id.'/cut-B.json'), true);
            expect($b['evidence']['previous_sha256'])->toBe($a['sha256'])
                ->and($b['evidence']['phase'])->toBe('revoked')
                ->and(count($b['evidence']['used']))->toBe(37);
        });
    }
    expect($p->run->fresh()->getAttributes())->toEqual($scientific);
})->with(['start_upload', 'delete_document', 'delete_store']);

test('crash hook observes the dispatched target rather than the other prepared upload intent', function (string $kind, string $boundary) {
    [$p, $authorization, $prefix, $descriptor] = linuxTrial();
    linuxTarget($p, $authorization, $descriptor, $kind);
    $usedBefore = $authorization->state(static fn (array &$state) => $state['used']);
    $observed = null;
    linuxObserveCrashBoundary($kind, $boundary, function () use ($p, &$observed): void {
        $intent = $p->fresh()->providerControl->busyIntent;
        $observed = ['kind' => $intent->kind->value, 'id' => $intent->id,
            'observation' => $intent->observations()->latest('id')->firstOrFail()->state->value,
            'transaction' => DB::transactionLevel()];
        // Local fault injection only. The Linux fixture instead pauses and is
        // killed externally; neither path grants another request.
        throw new RuntimeException('local_operational_boundary');
    });
    app(FileSearchTrialWorker::class)->within($authorization, 'synthetic-operator', function () use ($p) {
        $job = app('queue')->connection('file_search_trial')->pop('file-search-trial-'.$p->run_id);
        expect($job)->not->toBeNull();
        $job->fire();
    });
    // Read only after the hook has unwound and released the journal lock.
    $usedAtBoundary = $authorization->state(static fn (array &$state) => $state['used']);
    expect($observed)->not->toBeNull()
        ->and($observed['kind'])->toBe($kind)
        ->and($observed['observation'])->toBe('dispatched')
        ->and($observed['transaction'])->toBe(0);
    $root = $p->operations()->whereNull('intent_id')->where('kind', $kind)->sole();
    $consumed = $boundary !== 'before-journal';
    expect($observed['id'])->toBe($root->id)
        ->and(isset($usedAtBoundary[$root->id]))->toBe($consumed)
        ->and(count($usedAtBoundary))->toBe(count($usedBefore) + ($kind === 'finish_upload' ? 1 : 0) + (int) $consumed)
        ->and(array_intersect_key($usedAtBoundary, $usedBefore))->toBe($usedBefore);
    if ($kind === 'finish_upload') {
        $start = $p->operations()->whereNull('intent_id')->where('kind', 'start_upload')->sole();
        expect($usedAtBoundary[$start->id])->toBe('preparation');
    }
    expect($p->fresh()->preparation_status->value)->toBe('needs_review')
        ->and(config('file_search.allow_real'))->toBeFalse();
})->with(['start_upload', 'finish_upload'])->with(['before-journal', 'after-journal', 'response-received']);

test('abandoned store recovery preserves the prepared root and its uncertain observation without replay', function (string $stage) {
    [$p, $authorization, $prefix] = linuxTrial();
    $provider = new FileSearchTrialFakeProvider($p->run_id);
    Http::fake(['https://generativelanguage.googleapis.com/*' => $provider(...)]);
    $scientific = $p->run->getAttributes();
    app(FileSearchTrialWorker::class)->within($authorization, 'synthetic-operator', function () use ($p, $prefix, $stage) {
        $rootId = app(FileSearchProviderLock::class)->exclusive('projects/123456789012', function ($lease) use ($p, $stage) {
            $admission = app(FileSearchAdmission::class);
            $owner = $p->run->project->user;
            $claim = $admission->claim($owner, $p->run_id, $lease);
            $admission->recordDispatchBarrier($owner, $claim, $lease, authorized: true, simulation: true);
            $profile = AnalysisConfiguration::validate($p->run->configuration_snapshot)['indexing_profile'];
            if ($stage === 'consumed_before_http') {
                app(FileSearchTrial::class)->beforeTransport($p->run_id, 'POST', '/v1beta/fileSearchStores',
                    $profile, ['displayName' => 'soa-'.$p->correlation_key], []);
            } elseif ($stage === 'response_without_resolution') {
                (new FileSearchGateway($profile, $p->run_id))->createStore('soa-'.$p->correlation_key);
            }

            return $claim->intentId;
        });
        // Simulate only recovery after process death; never claim termination.
        $journal = file_get_contents($prefix.'.jsonl');
        $used = app(FileSearchTrial::class)->evidence($p->run_id)['used'];
        $sent = count(Http::recorded());
        app()->instance(FileSearchDocumentClock::class, new FileSearchQueueSimulationClock(app(FileSearchDocumentClock::class)->now()->addSeconds(306)));
        expect(app(RecoverFileSearchDispatches::class)->handle(1))->toBe(0);
        linuxAssertUncertainStore($p);
        $root = $p->operations()->whereKey($rootId)->sole();
        expect($p->fresh()->preparation_status->value)->toBe('needs_review')
            ->and($p->fresh()->getAttribute('lease_token'))->toBeNull()
            ->and($p->fresh()->providerControl->getAttribute('busy_token'))->toBeNull()
            ->and($p->fresh()->providerControl->getAttribute('pause_code'))->toBe('store_uncertain')
            ->and($p->operations()->whereNull('intent_id')->count())->toBe(1)
            ->and($root->observations()->orderBy('id')->pluck('state')->map->value->all())->toBe(['dispatched', 'uncertain'])
            ->and(count(Http::recorded()))->toBe($sent)
            ->and(app(FileSearchTrial::class)->evidence($p->run_id)['used'])->toBe($used)
            ->and(count($used))->toBe($stage === 'before_consumption' ? 0 : 1);
        expect(file_get_contents($prefix.'.jsonl'))->toBe($journal);
        expect(fn () => app(FileSearchStoreCreation::class)->handle($p->run_id))
            ->toThrow(FileSearchCoordinationException::class, 'trial_cleanup_only');
        linuxAssertCleanupOnlyAppend($journal, file_get_contents($prefix.'.jsonl'));
        expect(count(Http::recorded()))->toBe($sent)
            ->and(app(FileSearchTrial::class)->evidence($p->run_id)['used'])->toBe($used)
            ->and($root->observations()->orderBy('id')->pluck('state')->map->value->all())->toBe(['dispatched', 'uncertain']);
        linuxAssertUncertainStore($p);
        file_put_contents(storage_path('framework/testing/linux-recovery-query-evidence.jsonl'), json_encode([
            'stage' => $stage, 'legacy_sql' => $p->operations()->latest('id')->toSql(),
            'legacy_state' => $p->operations()->latest('id')->firstOrFail()->state->value,
            'root_state' => $root->state->value,
            'observation_state' => $root->observations()->latest('id')->firstOrFail()->state->value,
            'used_preserved' => count($used), 'transport' => 'http_fake',
        ], JSON_THROW_ON_ERROR)."\n", FILE_APPEND | LOCK_EX);
    });
    expect($p->run->fresh()->getAttributes())->toEqual($scientific);
})->with(['before_consumption', 'consumed_before_http', 'response_without_resolution']);

test('physical project lock failure blocks store before HTTP and retry preserves the signed state', function () {
    [$preparation, $authorization, $prefix] = linuxTrial();
    $root = storage_path('framework/testing/project-lock-regression-'.bin2hex(random_bytes(12)));
    file_put_contents($root, 'synthetic non-directory');
    $make = static fn () => new FileSearchStoreCreation(app(FileSearchProviderLock::class),
        app(FileSearchAdmission::class), new RequestFileSearchPreparation(
            app(DocumentFiles::class), new ProjectFileLock($root)));
    try {
        app(FileSearchTrialWorker::class)->within($authorization, 'synthetic-operator', function () use ($make, $preparation, $authorization) {
            $before = $authorization->state(static fn (array &$state) => $state['used']);
            expect(fn () => $make()->handle($preparation->run_id))
                ->toThrow(FileSearchCoordinationException::class, 'store_preparation_blocked');
            Http::assertNothingSent();
            expect($authorization->state(static fn (array &$state) => $state['used']))->toBe($before);
            expect($preparation->fresh()->remote_store_name)->toBeNull();
        });
        unlink($root); // Only this synthetic obstacle, never a real lock inode.
        mkdir($root, 0770);
        $provider = new FileSearchTrialFakeProvider($preparation->run_id);
        Http::fake(['https://generativelanguage.googleapis.com/*' => $provider(...)]);
        app(FileSearchTrialWorker::class)->within($authorization, 'synthetic-operator', function () use ($make, $preparation, $authorization) {
            expect($make()->handle($preparation->run_id))->toBeTrue();
            Http::assertSentCount(1);
            expect($preparation->fresh()->remote_store_name)->toBe('fileSearchStores/synthetic-linux');
            expect($authorization->state(static fn (array &$state) => count($state['used'])))->toBe(1);
        });
    } finally {
        if (is_dir($root)) {
            unlink($root.'/project-'.$preparation->run->project_id.'.lock');
            rmdir($root);
        } elseif (is_file($root)) {
            unlink($root);
        }
    }
});

test('early duplicate creation is blocked by the occupied provider without changing its durable claim', function () {
    [$preparation, $authorization, $prefix] = linuxTrial();
    app(FileSearchTrialWorker::class)->within($authorization, 'synthetic-operator', function () use ($preparation, $prefix) {
        $owner = $preparation->run->project->user;
        $locks = app(FileSearchProviderLock::class);
        $lease = $locks->acquire('projects/123456789012');
        try {
            $admission = app(FileSearchAdmission::class);
            $claim = $admission->claim($owner, $preparation->run_id, $lease);
            $admission->recordDispatchBarrier($owner, $claim, $lease, authorized: true, simulation: true);
            $before = $preparation->fresh()->getAttributes();
            $journal = file_get_contents($prefix.'.jsonl');
            // The duplicate's prerequisite is valid; physical exclusion is the rejection.
            expect(app(RequestFileSearchPreparation::class)->handle($owner, $preparation->run)->run_id)->toBe($preparation->run_id);
            expect(fn () => $locks->acquire('projects/123456789012'))
                ->toThrow(FileSearchCoordinationException::class, 'provider_busy');
            expect(fn () => app(FileSearchStoreCreation::class)->handle($preparation->run_id))
                ->toThrow(FileSearchCoordinationException::class, 'store_preparation_blocked');
            expect($preparation->fresh()->getAttributes())->toBe($before)
                ->and($preparation->operations()->where('state', 'dispatched')->count())->toBe(1)
                ->and(file_get_contents($prefix.'.jsonl'))->toBe($journal);
            Http::assertNothingSent();
        } finally {
            $lease->release();
        }
    });
});
