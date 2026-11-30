<?php

use App\Actions\RecoverFileSearchDispatches;
use App\Jobs\AdvanceFileSearchPreparation;
use App\Models\FileSearchOperation;
use App\Services\FileSearch\FileSearchAdmission;
use App\Services\FileSearch\FileSearchCoordinationException;
use App\Services\FileSearch\FileSearchDocumentClock;
use App\Services\FileSearch\FileSearchProviderLock;
use App\Services\FileSearch\FileSearchStoreCreation;
use App\Services\FileSearch\FileSearchTrial;
use App\Services\FileSearch\FileSearchTrialAuthorization;
use App\Services\FileSearch\FileSearchTrialWorker;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FileSearchQueueSimulationClock;
use Tests\Support\LinuxFileSearchProcess as Observer;
use Tests\TestCase;

require_once __DIR__.'/../Support/file_search_linux_fixtures.php';

// Not part of the default suite: CI invokes this directory explicitly, sequentially.
if (PHP_OS_FAMILY !== 'Linux') {
    test('Linux operational evidence requires Linux')->skip('Prepared for Linux CI; Windows cannot certify it.');

    return;
}

pest()->extend(TestCase::class)->use(DatabaseMigrations::class);

beforeEach(function () {
    expect(extension_loaded('pcntl'))->toBeTrue()
        ->and(extension_loaded('posix'))->toBeTrue()
        ->and(function_exists('pcntl_async_signals'))->toBeTrue()
        ->and(function_exists('pcntl_alarm'))->toBeTrue()
        ->and(function_exists('posix_kill'))->toBeTrue()
        ->and(posix_kill(getmypid(), 0))->toBeTrue();
    linuxConfigureFixture();
});

afterEach(function () {
    Date::setTestNow(null);
    Carbon::setTestNow(null);
});

/** Sanitized, append-only observations; never publish fixture descriptors or ledgers. */
function linuxReport(string $scenario, array $result): void
{
    $directory = storage_path('framework/testing/linux-operational');
    if (! is_dir($directory)) {
        mkdir($directory, 0700, true);
    }
    file_put_contents($directory.'/observations.jsonl', json_encode(['scenario' => $scenario,
        'transport' => 'http_fake', 'linux_approved' => false, ...$result], JSON_THROW_ON_ERROR)."\n", FILE_APPEND | LOCK_EX);
}

function linuxBackendGone(int $backend): void
{
    expect(Observer::waitUntil(fn () => DB::selectOne('select count(*) as n from pg_stat_activity where pid = ?', [$backend])->n === 0, 10))
        ->toBeTrue('PostgreSQL backend must exit before recovery.');
}

test('native 90 second timeout terminates independently of fake HTTP and database locks', function (string $mode) {
    [$p, $authorization, $prefix, $descriptor] = linuxTrial();
    $blocker = DB::build(config('database.connections.pgsql'));
    $worker = null;
    $started = null;
    $rootExit = null;
    $groupExit = null;
    $backendExit = null;
    $naturalMembers = [];
    $blockedDuringFailure = false;
    try {
        if ($mode === 'query-db-lock') {
            $blocker->select('select pg_advisory_lock(77382041)');
        }
        $worker = new Observer($descriptor, $mode, $prefix.'.events');
        $started = $worker->awaitEvent('processing');
        $worker->awaitEvent($mode === 'query-db-lock' ? 'query_wait' : 'paused');
        if ($mode === 'query-db-lock') {
            expect(Observer::waitUntil(fn () => DB::selectOne('select wait_event_type from pg_stat_activity where pid = ?', [$started['backend_pid']])?->wait_event_type === 'Lock', 5))->toBeTrue();
        }
        expect($started['timeout'])->toBe(90)->and($started['attempts'])->toBe(1)->and($started['async_signals'])->toBeTrue();
        $reserved = DB::table('jobs')->where('id', $started['job_id'])->sole();
        $lease = $p->fresh()->getAttribute('lease_expires_at');
        $claimed = $p->fresh()->providerControl->getAttribute('busy_since');
        expect($lease->diffInSeconds($claimed, true))->toBe(105.0)
            ->and($lease->getTimestampMs() / 1000 - $started['wall'] - 90)->toBeGreaterThan(0)
            ->and($reserved->reserved_at + 120 - $lease->getTimestampMs() / 1000)->toBeGreaterThan(0);
        if ($mode === 'failure-db-lock') {
            $blocker->beginTransaction();
            $blocker->table('jobs')->where('id', $started['job_id'])->lockForUpdate()->first();
        }
        if ($mode === 'http-timeout-descendants') {
            $child = $worker->awaitEvent('descendant')['child_pid'];
            expect(Observer::waitUntil(fn () => posix_getsid($child) === $child, 5))->toBeTrue();
            expect(Observer::waitUntil(fn () => count($worker->liveMembers()) >= 3, 5))->toBeTrue('The probe requires a real child and grandchild.');
        }
        // 90 is unchanged; five seconds is the observation/exit tolerance, below lease 105.
        // No test helper sends a signal during this window.
        Observer::waitUntil(function () use ($worker, $started, &$rootExit, &$groupExit, &$backendExit): bool {
            $instant = hrtime(true) / 1e9;
            if (! $worker->rootRunning()) {
                $rootExit ??= $instant;
            }
            if ($worker->liveMembers() === []) {
                $groupExit ??= $instant;
            }

            // The blocker is still held: observer cleanup must not make SQL look safe.
            if ($rootExit !== null && $backendExit === null
                && DB::selectOne('select count(*) as n from pg_stat_activity where pid = ?', [$started['backend_pid']])->n === 0) {
                $backendExit = hrtime(true) / 1e9;
            }

            return $rootExit !== null && $groupExit !== null && $backendExit !== null;
        }, max(0, $started['monotonic'] + 95 - hrtime(true) / 1e9));
        $naturalMembers = $worker->members();
        $activity = DB::selectOne('select wait_event_type from pg_stat_activity where pid = ?', [$started['backend_pid']]);
        $blockedDuringFailure = $activity?->wait_event_type === 'Lock';
        $end = hrtime(true) / 1e9;
        linuxReport($mode, [
            'root_exit_seconds' => $rootExit === null ? null : $rootExit - $started['monotonic'],
            'group_exit_seconds' => $groupExit === null ? null : $groupExit - $started['monotonic'],
            'backend_exit_before_blocker_release_seconds' => $backendExit === null ? null : $backendExit - $started['monotonic'],
            'survivors_before_cleanup' => $naturalMembers, 'database_lock_at_deadline' => $blockedDuringFailure,
            'reservation_to_claim_seconds' => $claimed->getTimestampMs() / 1000 - $reserved->reserved_at,
            'lease_after_job_deadline_seconds' => $lease->getTimestampMs() / 1000 - $started['wall'] - 90,
            'retry_after_lease_seconds' => $reserved->reserved_at + 120 - $lease->getTimestampMs() / 1000,
            'observed_for_seconds' => $end - $started['monotonic'],
            'external_cleanup_required' => $rootExit === null || $groupExit === null || $backendExit === null,
        ]);
    } finally {
        $worker?->killAndConfirm();
        if ($blocker->transactionLevel() > 0) {
            $blocker->rollBack();
        }
        if ($mode === 'query-db-lock') {
            $blocker->select('select pg_advisory_unlock(77382041)');
        }
        $blocker->disconnect();
        if ($started !== null) {
            linuxBackendGone($started['backend_pid']);
        }
    }
    // These are conformance assertions, not expected failures or skips.
    expect($rootExit)->not->toBeNull('Native timeout did not terminate the root by 95 s; external cleanup is not evidence.')
        ->and($groupExit)->not->toBeNull('Native timeout left executable descendants; systemd containment remains unapproved.')
        ->and($backendExit)->not->toBeNull('PostgreSQL backend survived until observer cleanup; recovery remains forbidden.');
    expect($rootExit - $started['monotonic'])->toBeGreaterThanOrEqual(89)
        ->toBeLessThanOrEqual(95)
        ->and($groupExit - $started['monotonic'])->toBeLessThanOrEqual(95)
        ->and($backendExit - $started['monotonic'])->toBeLessThanOrEqual(95);
    expect(config('file_search.allow_real'))->toBeFalse()->and(FileSearchTrialAuthorization::operationallyApproved())->toBeTrue()->and(config('file_search.allow_real'))->toBeFalse();
})->with(['http-timeout', 'failure-db-lock', 'query-db-lock', 'http-timeout-descendants']);

test('reservation lease and retry margins remain effective with SQL latency early duplicates and abrupt death', function () {
    [$p, $authorization, $prefix, $descriptor] = linuxTrial();
    $worker = new Observer($descriptor, 'reservation-latency', $prefix.'.events');
    $duplicate = null;
    try {
        $started = $worker->awaitEvent('processing');
        $worker->awaitEvent('paused');
        $row = DB::table('jobs')->where('id', $started['job_id'])->sole();
        $before = $p->fresh();
        $lease = $before->getAttribute('lease_expires_at');
        $busy = $before->providerControl->getAttribute('busy_since');
        $queue = 'file-search-trial-'.$p->run_id;
        $occupiedJournal = file_get_contents($prefix.'.jsonl');
        app(FileSearchTrialWorker::class)->within($authorization, 'synthetic-operator', function () use ($p, $queue) {
            app('queue')->connection('file_search_trial')->push(new AdvanceFileSearchPreparation($p->run_id), '', $queue);
        });
        $duplicate = new Observer($descriptor, 'normal', $prefix.'.duplicate-events');
        // A failed job emits no JobProcessed: the production boundary must reject
        // the daemon's next pop instead of renewing an executing deadline.
        // Observe the terminal rejection explicitly, never race it with cleanup.
        $terminal = $duplicate->awaitEvent('fixture_error');
        $rejected = $duplicate->event('job_exception');
        expect($terminal['type'])->toBe('worker_boundary_protocol')
            ->and($terminal['exception']['class'])->toBe(RuntimeException::class)
            ->and($terminal['exception']['file'])->toBe('app/Services/Operations/WorkerDeadline.php')
            ->and($rejected['exception']['class'])->toBe(FileSearchCoordinationException::class)
            ->and($rejected['exception']['message'])->toBe('store_preparation_blocked')
            ->and($rejected['monotonic'])->toBeLessThan($terminal['monotonic'])
            ->and($rejected['job_id'])->not->toBe($started['job_id']);
        expect(Observer::waitUntil(fn () => ! $duplicate->process->isRunning()
            && ! $duplicate->rootRunning() && $duplicate->liveMembers() === [], 10))->toBeTrue();
        expect($duplicate->process->getExitCode())->toBe(1);
        linuxBackendGone($duplicate->event('boot')['backend_pid']);
        expect($duplicate->event('http'))->toBeNull()
            ->and($duplicate->event('processed'))->toBeNull()
            ->and(file_get_contents($prefix.'.jsonl'))->toBe($occupiedJournal)
            ->and($p->fresh()->getAttribute('lease_token'))->toBe($before->getAttribute('lease_token'))
            ->and($p->operations()->where('state', 'dispatched')->count())->toBe(1)
            ->and(fn () => app(FileSearchProviderLock::class)->acquire('projects/123456789012'))
            ->toThrow(FileSearchCoordinationException::class, 'provider_busy');

        $duplicate->killAndConfirm();
        $worker->killAndConfirm(); // Deliberate abrupt death, never credited as timeout.
        linuxBackendGone($started['backend_pid']);
        $state = file_get_contents($prefix.'.jsonl');
        app(FileSearchTrialWorker::class)->within($authorization, 'synthetic-operator', function () {
            expect(app(RecoverFileSearchDispatches::class)->handle(1))->toBe(0);
        });
        expect($p->fresh()->getAttribute('lease_token'))->toBe($before->getAttribute('lease_token'));

        // Real wall time throughout: do not accelerate the 105/120 evidence.
        expect(Observer::waitUntil(fn () => microtime(true) >= $lease->getTimestampMs() / 1000 + 0.1, 110))->toBeTrue();
        $recoveredAt = microtime(true);
        app(FileSearchTrialWorker::class)->within($authorization, 'synthetic-operator', function () {
            expect(app(RecoverFileSearchDispatches::class)->handle(1))->toBe(0);
        });
        expect($p->fresh()->preparation_status->value)->toBe('needs_review')
            ->and($p->fresh()->getAttribute('lease_token'))->toBeNull()
            ->and($p->operations()->whereNull('intent_id')->where('kind', 'create_store')->sole()->observations()->latest('id')->firstOrFail()->state->value)->toBe('uncertain')
            ->and(file_get_contents($prefix.'.jsonl'))->toBe($state);
        $connection = app('queue')->connection('file_search_trial');
        expect($connection->pop($queue))->toBeNull('Lease expiry must precede queue redelivery.');
        expect(Observer::waitUntil(fn () => microtime(true) >= $row->reserved_at + 119, 20))->toBeTrue();
        expect($connection->pop($queue))->toBeNull('Reserved job became available before retry_after=120.');
        expect(Observer::waitUntil(fn () => microtime(true) >= $row->reserved_at + 120.1, 5))->toBeTrue();
        $redelivery = $connection->pop($queue);
        expect($redelivery)->not->toBeNull()->and($redelivery->attempts())->toBe(2);
        $redelivery->delete();
        $reservationToClaim = $busy->getTimestampMs() / 1000 - $row->reserved_at;
        $timeoutToLease = $lease->getTimestampMs() / 1000 - $started['wall'] - 90;
        $leaseToRetry = $row->reserved_at + 120 - $lease->getTimestampMs() / 1000;
        linuxReport('real-margins', ['reservation_to_claim_seconds' => $reservationToClaim,
            'timeout_to_lease_seconds' => $timeoutToLease, 'lease_to_retry_seconds' => $leaseToRetry,
            'recovered_after_lease_seconds' => $recoveredAt - $lease->getTimestampMs() / 1000,
            'redelivery_elapsed_seconds' => microtime(true) - $row->reserved_at,
            'external_kill_intentional' => true]);
        expect($reservationToClaim)->toBeGreaterThanOrEqual(2)
            ->and($timeoutToLease)->toBeGreaterThan(0)
            ->and($leaseToRetry)->toBeGreaterThan(0);
        Http::assertNothingSent();
    } finally {
        $duplicate?->killAndConfirm();
        $worker->killAndConfirm();
    }
});

test('SIGKILL around durable creation barriers preserves budgets scientific state and conservative recovery', function (string $boundary, bool $dispatched, int $used, bool $confirmed) {
    [$p, $authorization, $prefix, $descriptor] = linuxTrial();
    $original = $p->run->getAttributes();
    $worker = new Observer($descriptor, $boundary, $prefix.'.events');
    try {
        $started = $worker->awaitEvent('processing');
        $worker->awaitEvent('boundary');
        $worker->killAndConfirm();
        linuxBackendGone($started['backend_pid']);
        $journal = file_get_contents($prefix.'.jsonl');
        $durable = $p->operations()->orderBy('id')->get()->map(fn ($o) => [$o->id, $o->state->value])->all();
        $count = $p->operations()->where('state', 'dispatched')->count();
        expect($count)->toBe($dispatched ? 1 : 0)
            ->and($p->fresh()->remote_store_name !== null)->toBe($confirmed);
        // Acceleration is confined to recovery classification, not the measured timing test.
        $clock = new FileSearchQueueSimulationClock(app(FileSearchDocumentClock::class)->now()->addSeconds(306));
        app()->instance(FileSearchDocumentClock::class, $clock);
        app(FileSearchTrialWorker::class)->within($authorization, 'synthetic-operator', function () use ($p, $used, $confirmed, $dispatched, $prefix, $journal) {
            expect(count(app(FileSearchTrial::class)->evidence($p->run_id)['used']))->toBe($used);
            expect(app(RecoverFileSearchDispatches::class)->handle(1))->toBe($dispatched && ! $confirmed ? 0 : 1);
            if ($dispatched && ! $confirmed) {
                expect($p->fresh()->preparation_status->value)->toBe('needs_review')
                    ->and($p->operations()->whereNull('intent_id')->where('kind', 'create_store')->sole()->observations()->latest('id')->firstOrFail()->state->value)->toBe('uncertain');
                expect(file_get_contents($prefix.'.jsonl'))->toBe($journal);
                expect(fn () => app(FileSearchStoreCreation::class)->handle($p->run_id))
                    ->toThrow(FileSearchCoordinationException::class, 'trial_cleanup_only');
                linuxAssertUncertainStore($p);
            }
            expect(count(app(FileSearchTrial::class)->evidence($p->run_id)['used']))->toBe($used);
        });
        if ($dispatched && ! $confirmed) {
            linuxAssertCleanupOnlyAppend($journal, file_get_contents($prefix.'.jsonl'));
        } else {
            expect(file_get_contents($prefix.'.jsonl'))->toBe($journal);
        }
        expect($p->run->fresh()->getAttributes())->toEqual($original)
            ->and($p->operations()->whereNull('intent_id')->count())->toBeLessThanOrEqual(1);
        foreach ($durable as [$id, $state]) {
            expect(FileSearchOperation::findOrFail($id)->state->value)->toBe($state);
        }
        expect(Storage::disk('local')->exists('private/file-search-trials/'.$p->run_id.'/cut-A.json'))->toBeFalse()
            ->and(Storage::disk('local')->exists('private/file-search-trials/'.$p->run_id.'/cut-B.json'))->toBeFalse();
        Http::assertNothingSent();
        linuxReport($boundary, ['sigkill_confirmed' => true, 'barrier_durable' => $dispatched,
            'used_preserved' => $used, 'confirmed_identity' => $confirmed,
            'recovery_clock' => 'accelerated_only_after_death', 'cuts' => 'not_yet_eligible']);
    } finally {
        $worker->killAndConfirm();
    }
})->with([
    'before prepared commit' => ['before-prepared-commit', false, 0, false],
    'after prepared commit' => ['after-prepared-commit', false, 0, false],
    'before barrier commit' => ['before-dispatched-commit', false, 0, false],
    'after barrier commit' => ['after-dispatched-commit', true, 0, false],
    'before journal consumption' => ['before-journal', true, 0, false],
    'after journal before HTTP' => ['after-journal', true, 1, false],
    'after fake response before result' => ['response-received', true, 1, false],
    'before result commit' => ['before-confirmed-commit', true, 1, false],
    'after result commit' => ['after-confirmed-commit', true, 1, true],
]);

test('SIGKILL at upload and delete boundaries preserves authorization and never replays uncertain mutations', function (string $kind, string $boundary) {
    [$p, $authorization, $prefix, $descriptor] = linuxTrial();
    linuxTarget($p, $authorization, $descriptor, $kind);
    $scientific = $p->run->fresh()->getAttributes();
    $cut = 'private/file-search-trials/'.$p->run_id.'/cut-A.json';
    $a = Storage::disk('local')->exists($cut) ? Storage::disk('local')->get($cut) : null;
    $usedBefore = $authorization->state(static fn (array &$state) => count($state['used']));
    $worker = new Observer($descriptor, $boundary, $prefix.'.events');
    try {
        $boot = $worker->awaitEvent('boot');
        $worker->awaitEvent('boundary');
        $worker->killAndConfirm();
        linuxBackendGone($boot['backend_pid']);
        $journal = file_get_contents($prefix.'.jsonl');
        $targetConsumed = in_array($boundary, ['after-journal', 'response-received', 'before-confirmed-commit', 'after-confirmed-commit'], true);
        $usedAtDeath = $authorization->state(static fn (array &$state) => count($state['used']));
        expect($usedAtDeath)->toBe($usedBefore + ($kind === 'finish_upload' ? 1 : 0) + (int) $targetConsumed);
        $roots = $p->operations()->whereNull('intent_id')->where('kind', $kind)->get();
        $root = $roots->last();
        expect($root)->not->toBeNull();
        $observations = $root->observations()->orderBy('id')->pluck('state')->map->value->all();
        $dispatched = in_array('dispatched', $observations, true);
        $resolved = array_intersect($observations, ['confirmed', 'awaiting_remote']) !== [];
        expect($dispatched)->toBe($boundary !== 'before-dispatched-commit')
            ->and($resolved)->toBe($boundary === 'after-confirmed-commit');
        $fixture = json_decode(file_get_contents($descriptor), true, 32, JSON_THROW_ON_ERROR);
        app()->instance(FileSearchDocumentClock::class, new FileSearchQueueSimulationClock(CarbonImmutable::parse($fixture['clock'])->addSeconds(140)));
        $beforeHttp = count(Http::recorded());
        app(FileSearchTrialWorker::class)->within($authorization, 'synthetic-operator', function () use ($p, $kind, $dispatched, $resolved) {
            $before = app(FileSearchTrial::class)->evidence($p->run_id);
            if (str_starts_with($kind, 'delete_')) {
                // The restarted fake deliberately reports the resource still present.
                // Loss after DELETE permits an exact GET, never another DELETE.
                app(FileSearchAdmission::class)->cleanup($p->run->project->user, $p->run_id, true, true);
                if ($dispatched) {
                    expect($p->operations()->whereNull('intent_id')->where('kind', $kind)->count())
                        ->toBe(1);
                }
            } else {
                app(RecoverFileSearchDispatches::class)->handle(1);
                if ($dispatched && ! $resolved) {
                    expect($p->fresh()->preparation_status->value)->toBe('needs_review');
                }
                expect($p->operations()->whereNull('intent_id')->where('kind', $kind)->count())->toBe(1);
            }
            $after = app(FileSearchTrial::class)->evidence($p->run_id);
            expect(array_intersect_key($after['used'], $before['used']))->toBe($before['used'])
                ->and($after['manifest'])->toBe($before['manifest'])
                ->and(count($after['used']))->toBeLessThanOrEqual(126);
        });
        $newRequests = Http::recorded()->slice($beforeHttp);
        if (str_starts_with($kind, 'delete_') && $dispatched) {
            expect($newRequests)->toHaveCount(1);
            [$request] = $newRequests->sole();
            expect($request->method())->toBe('GET')
                ->and($request->url())->toBe('https://generativelanguage.googleapis.com/v1beta/'.$root->getAttribute('remote_resource_name'));
        } elseif (! str_starts_with($kind, 'delete_')) {
            expect($newRequests)->toHaveCount(0);
        }
        expect(str_starts_with(file_get_contents($prefix.'.jsonl'), $journal))->toBeTrue()
            ->and($p->run->fresh()->getAttributes())->toEqual($scientific);
        if ($a !== null) {
            expect(Storage::disk('local')->get($cut))->toBe($a);
        }
        expect(Storage::disk('local')->exists('private/file-search-trials/'.$p->run_id.'/cut-B.json'))->toBeFalse();
        linuxReport($kind.':'.$boundary, ['sigkill_confirmed' => true, 'barrier_durable' => $dispatched,
            'result_durable' => $resolved, 'journal_prefix_preserved' => true, 'cut_a_preserved' => $a !== null,
            'recovery_clock' => 'accelerated_only_after_death']);
    } finally {
        $worker->killAndConfirm();
    }
})->with(['start_upload', 'finish_upload', 'delete_document', 'delete_store'])->with([
    'before-dispatched-commit', 'after-dispatched-commit', 'before-journal', 'after-journal',
    'response-received', 'before-confirmed-commit', 'after-confirmed-commit',
]);
