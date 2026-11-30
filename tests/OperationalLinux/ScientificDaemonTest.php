<?php

use App\Jobs\AdvanceScientificProcessing;
use App\Models\RunScientificProcessing;
use App\Models\RunStage;
use App\Services\Analysis\ScientificProcessing;
use App\Services\Analysis\ScientificReceipt;
use App\Services\FileSearch\FileSearchCoordinationException;
use App\Services\FileSearch\FileSearchDocumentClock;
use App\Services\FileSearch\FileSearchProviderLock;
use App\Services\FileSearch\FileSearchTrial;
use App\Services\FileSearch\FileSearchTrialWorker;
use App\Services\Operations\SystemdWorkerBoundary;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\LinuxFileSearchProcess as Observer;
use Tests\TestCase;

require_once __DIR__.'/../Support/scientific_linux_fixtures.php';

if (PHP_OS_FAMILY !== 'Linux') {
    test('scientific systemd evidence requires Linux')->skip('Windows cannot certify this boundary.');

    return;
}

pest()->extend(TestCase::class)->use(DatabaseMigrations::class);
beforeEach(fn () => integratedConfigure());
afterEach(function () {
    Date::setTestNow(null);
    Carbon::setTestNow(null);
});

function scientificNativeBackendGone(int $backend, float $seconds = 5): bool
{
    return Observer::waitUntil(fn () => DB::selectOne('select count(*) as n from pg_stat_activity where pid = ?', [$backend])->n === 0, $seconds);
}

test('scientific native 150 second boundary kills SQL and escaped descendants before lease and redelivery', function (string $mode) {
    [$run, , $prefix, $descriptor] = scientificNativeFixture();
    $blocker = DB::build(config('database.connections.pgsql'));
    $worker = null;
    $start = null;
    try {
        if ($mode === 'query-db-lock') {
            $blocker->select('select pg_advisory_lock(77382041)');
        }
        $worker = new Observer($descriptor, $mode, $prefix.'.science.events');
        $start = $worker->awaitEvent('processing');
        $worker->awaitEvent($mode === 'query-db-lock' ? 'query_wait' : 'paused');
        expect($worker->awaitEvent('options')['timeout'])->toBe(150)
            ->and($worker->awaitEvent('options')['tries'])->toBe(1);
        expect($start['connection'])->toBe('scientific_trial')
            ->and($start['queue'])->toBe('scientific-trial-'.$run->id)
            ->and($start['timeout'])->toBe(150)->and($start['attempts'])->toBe(1);
        expect($start['postgres_check'])->toBe('250ms');
        if ($mode === 'http-timeout-descendants') {
            $child = $worker->awaitEvent('descendant')['child_pid'];
            expect(Observer::waitUntil(fn () => posix_getsid($child) === $child, 5))->toBeTrue();
            expect(Observer::waitUntil(fn () => count($worker->liveMembers()) >= 3, 5))->toBeTrue();
        }
        $processing = RunScientificProcessing::findOrFail($run->id);
        expect($processing->lease_expires_at->diffInSeconds(CarbonImmutable::createFromTimestampUTC($start['queue_wall']), true))
            ->toBeGreaterThan(179)->toBeLessThan(185);
        expect(Observer::waitUntil(fn () => ! $worker->rootRunning() && $worker->liveMembers() === [],
            max(0, $start['monotonic'] + 155 - hrtime(true) / 1e9)))->toBeTrue();
        $elapsed = hrtime(true) / 1e9 - $start['monotonic'];
        expect($elapsed)->toBeGreaterThanOrEqual(149)->toBeLessThanOrEqual(155);
        // Observer still holds advisory lock; it cannot be the mechanism that frees PostgreSQL.
        expect(scientificNativeBackendGone($start['backend_pid'], max(0, 155 - $elapsed)))->toBeTrue();
        expect(config('queue.connections.scientific_trial.retry_after'))->toBe(210)
            ->and(config('queue.connections.database.retry_after'))->toBe(90)
            ->and(config('queue.connections.file_search_trial.retry_after'))->toBe(120);
        $report = ['scenario' => 'science:'.$mode, 'transport' => 'http_fake', 'linux_approved' => false,
            'elapsed_seconds' => $elapsed, 'backend_gone_before_unblock' => true,
            'survivors' => $worker->liveMembers()];
        file_put_contents(storage_path('framework/testing/linux-operational/observations.jsonl'),
            json_encode($report, JSON_THROW_ON_ERROR)."\n", FILE_APPEND | LOCK_EX);
    } finally {
        $worker?->killAndConfirm();
        $blocker->select('select pg_advisory_unlock_all()');
        $blocker->disconnect();
    }
})->with(['query-db-lock', 'http-timeout-descendants']);

test('scientific native redelivery at 210 is not a second transport and receipt recovery remains fenced', function (bool $receipt) {
    [$run, $authorization, $prefix, $descriptor] = scientificNativeFixture();
    $transitions = [];
    $observe = static function (string $phase) use ($run, &$transitions): array {
        $processing = RunScientificProcessing::findOrFail($run->id);
        $stage = RunStage::where('run_id', $run->id)->orderBy('position')->firstOrFail();
        $snapshot = ['generation' => $processing->generation, 'status' => $processing->status,
            'stage' => $stage->state, 'requests_reserved' => $processing->requests_reserved,
            'lease_present' => $processing->lease_token !== null];
        $transitions[$phase] = $snapshot;
        file_put_contents(storage_path('framework/testing/linux-operational/observations.jsonl'),
            json_encode(['scenario' => 'science:recovery-transition', 'phase' => $phase, 'run_id' => $run->id,
                ...$snapshot, 'transport' => 'http_fake', 'linux_approved' => false], JSON_THROW_ON_ERROR)."\n", FILE_APPEND | LOCK_EX);

        return $snapshot;
    };
    $initial = $observe('before-job');
    expect($initial['requests_reserved'])->toBe(0)->and($initial['stage'])->toBe('pending');
    $worker = new Observer($descriptor, $receipt ? 'science-receipt' : 'science-no-receipt', $prefix.'.science.events');
    $redelivery = null;
    $publication = null;
    try {
        $start = $worker->awaitEvent('processing');
        $worker->awaitEvent($receipt ? 'receipt' : 'http');
        $processing = RunScientificProcessing::findOrFail($run->id);
        $sent = $observe('after-send');
        expect($sent['generation'])->toBe($initial['generation'])
            ->and($sent['requests_reserved'])->toBe(1)->and($sent['stage'])->toBe('sending');
        expect(fn () => app(FileSearchProviderLock::class)->acquire('projects/123456789012'))
            ->toThrow(FileSearchCoordinationException::class);
        expect(fn () => SystemdWorkerBoundary::assertStopped($run->id, true, $worker->unit))
            ->toThrow(RuntimeException::class, 'worker_recovery_live_or_unknown');
        $worker->killAndConfirm(); // Deliberate crash, not timeout evidence.
        expect(scientificNativeBackendGone($start['backend_pid']))->toBeTrue();
        SystemdWorkerBoundary::assertStopped($run->id, true, $worker->unit);
        expect($observe('after-termination'))->toBe($sent);
        $queue = app('queue')->connection('scientific_trial');
        expect($queue->pop('scientific-trial-'.$run->id))->toBeNull();
        // Check the final reserved second using the database queue's integer epoch.
        expect(Observer::waitUntil(fn () => (float) now()->format('U.u') >= $start['reserved_at'] + 209, 210))->toBeTrue();
        expect((float) now()->format('U.u'))->toBeLessThan($start['reserved_at'] + 210);
        expect($queue->pop('scientific-trial-'.$run->id))->toBeNull();
        // Real monotonic wait. No timestamp update, sleep seam or accelerated lease.
        expect(Observer::waitUntil(fn () => hrtime(true) / 1e9 >= $start['monotonic'] + 210, 211))->toBeTrue();
        $redelivery = new Observer($descriptor, 'redelivery', $prefix.'.redelivery.events');
        $second = $redelivery->awaitEvent('processing');
        expect($second['job_id'])->toBe($start['job_id'])->and($second['attempts'])->toBe(2);
        expect(Observer::waitUntil(fn () => ! $redelivery->rootRunning(), 10))->toBeTrue();
        expect($redelivery->event('http'))->toBeNull(); // tries=1 rejects before handle.
        $redelivery->killAndConfirm();
        expect(scientificNativeBackendGone($second['backend_pid']))->toBeTrue();
        $beforeRecover = $observe('after-redelivery-before-recover');
        expect($beforeRecover)->toBe($sent); // MaxAttempts rejects before handle, not a second claim.
        $exceptions = array_column($redelivery->events(), 'exception');
        expect(array_column($exceptions, 'class'))->toContain(MaxAttemptsExceededException::class);
        $stage = RunStage::where('run_id', $run->id)->orderBy('position')->firstOrFail();
        expect(app(ScientificReceipt::class)->read($processing, $stage) !== null)->toBe($receipt);
        $recovered = app(FileSearchTrialWorker::class)->within($authorization, 'synthetic-operator',
            fn () => app(ScientificProcessing::class)->recover(1));
        $afterRecover = $observe('after-recover');
        expect($recovered)->toBe($receipt ? 1 : 0);
        expect($afterRecover['stage'])->toBe($receipt ? 'response_recorded' : 'uncertain');
        expect($afterRecover['requests_reserved'])->toBe(1)
            ->and($afterRecover['generation'])->toBe($initial['generation'] + ($receipt ? 1 : 0))
            ->and($afterRecover['status'])->toBe($receipt ? 'active' : 'interrupted')
            ->and($afterRecover['lease_present'])->toBeFalse();
        $fencedState = $stage->fresh()->state;
        app(FileSearchTrialWorker::class)->within($authorization, 'synthetic-operator', function () use ($run, $processing): void {
            (new AdvanceScientificProcessing($run->id, $processing->generation))->handle(app(ScientificProcessing::class));
        });
        expect($stage->fresh()->state)->toBe($fencedState);
        expect($processing->fresh()->requests_reserved)->toBe(1);
        Http::assertNothingSent();
        if (! $receipt) {
            expect($stage->fresh()->error_code)->toBe('transport_outcome_unknown');
            expect($processing->fresh()->next_action_at)->toBeNull();
            $again = app(FileSearchTrialWorker::class)->within($authorization, 'synthetic-operator',
                fn () => app(ScientificProcessing::class)->recover(1));
            expect($again)->toBe(0)->and($observe('after-repeat-recover'))->toBe($afterRecover);
            expect(DB::table('jobs')->where('queue', 'scientific-trial-'.$run->id)->count())->toBe(0);
        }
        if ($receipt) {
            $job = (new AdvanceScientificProcessing($run->id, $processing->fresh()->generation))->delay(null);
            $queue->push($job, '', 'scientific-trial-'.$run->id);
            $publication = new Observer($descriptor, 'publish-receipt', $prefix.'.publication.events');
            $publication->awaitEvent('processed');
            expect($publication->event('http'))->toBeNull();
            $publication->killAndConfirm();
            expect($stage->fresh()->state)->toBe('completed');
        }
        $used = app(FileSearchTrialWorker::class)->within($authorization, 'synthetic-operator',
            fn () => app(FileSearchTrial::class)->evidence($run->id)['used']);
        expect(array_filter($used, 'is_array'))->toHaveCount(1);
        $report = ['scenario' => $receipt ? 'science:receipt-crash' : 'science:uncertain-crash',
            'transport' => 'http_fake', 'linux_approved' => false, 'redelivery_attempts' => $second['attempts'],
            'real_wait_seconds' => hrtime(true) / 1e9 - $start['monotonic'],
            'second_transport' => false, 'stage' => $stage->fresh()->state, 'transitions' => $transitions];
        file_put_contents(storage_path('framework/testing/linux-operational/observations.jsonl'),
            json_encode($report, JSON_THROW_ON_ERROR)."\n", FILE_APPEND | LOCK_EX);
    } finally {
        $worker->killAndConfirm();
        $redelivery?->killAndConfirm();
        $publication?->killAndConfirm();
    }
})->with([false, true]);

test('scientific restart is bounded by its persisted remaining deadline before handle', function () {
    [$run, , $prefix, $descriptor] = scientificNativeFixture();
    // This represents the final 30 seconds of an existing 3600-second window.
    // Job timeout remains 150; no accelerated elapsed clock or new lease is used.
    RunScientificProcessing::findOrFail($run->id)->forceFill([
        'deadline_at' => app(FileSearchDocumentClock::class)->now()->addSeconds(30),
    ])->save();
    $origin = hrtime(true) / 1e9;
    $worker = new Observer($descriptor, 'before-processing-stall', $prefix.'.deadline.events');
    try {
        $worker->awaitEvent('processing');
        expect(Observer::waitUntil(fn () => ! $worker->rootRunning() && $worker->liveMembers() === [],
            max(0, $origin + 35 - hrtime(true) / 1e9)))->toBeTrue();
        expect(hrtime(true) / 1e9 - $origin)->toBeGreaterThanOrEqual(29)->toBeLessThanOrEqual(35);
        expect($worker->event('http'))->toBeNull();
        expect($worker->awaitEvent('options')['timeout'])->toBe(150);
        $report = ['scenario' => 'science:persisted-deadline', 'transport' => 'http_fake',
            'linux_approved' => false, 'job_timeout' => 150, 'remaining_seconds' => 30,
            'elapsed_seconds' => hrtime(true) / 1e9 - $origin];
        file_put_contents(storage_path('framework/testing/linux-operational/observations.jsonl'),
            json_encode($report, JSON_THROW_ON_ERROR)."\n", FILE_APPEND | LOCK_EX);
    } finally {
        $worker->killAndConfirm();
    }
});
