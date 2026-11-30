<?php

namespace App\Services\FileSearch;

use App\Jobs\AdvanceFileSearchPreparation;
use App\Jobs\AdvanceScientificProcessing;
use App\Models\RunScientificProcessing;
use App\Services\Operations\SystemdWorkerBoundary;
use Closure;

/** Effective process context, never serialized in a job or inferred from its queue. */
final class FileSearchTrialWorker
{
    private ?int $runId = null;

    /** @template T
     * @param  Closure(): T  $work
     * @return T
     */
    public function within(FileSearchTrialAuthorization $authorization, string $operator, Closure $work): mixed
    {
        if ($this->runId !== null) {
            throw new FileSearchCoordinationException('trial_worker_already_bound');
        }
        app(FileSearchTrial::class)->attachAuthorization($authorization, $operator);
        $this->runId = app(FileSearchTrial::class)->runId();
        try {
            return $work();
        } finally {
            app(SystemdWorkerBoundary::class)->reset();
            $this->runId = null;
            // No permission leaks into a later worker invocation in the same application.
            app()->instance(FileSearchTrial::class, new FileSearchTrial);
        }
    }

    public function assertRun(int $runId): void
    {
        if ($this->runId !== $runId) {
            throw new FileSearchCoordinationException('trial_worker_scope');
        }
        app(FileSearchTrial::class)->assertSignedEnvironment();
    }

    /** Shared by the locked command and the Linux fake-HTTP operational fixture.
     * @return array<string, bool|int|string>
     */
    public function daemonArguments(int $runId, bool $science = false, bool $oneJob = false): array
    {
        $this->assertRun($runId);

        if ($science) {
            $profile = app(FileSearchTrial::class)->scientificProfile();
            app(FileSearchTrial::class)->assertScience($profile, publication: true);

            $deadline = RunScientificProcessing::query()->findOrFail($runId)->deadline_at;
            $name = app(SystemdWorkerBoundary::class)->prepare($runId, true, $deadline);

            return ['--name' => $name, 'connection' => 'scientific_trial', '--queue' => 'scientific-trial-'.$runId,
                '--timeout' => 150, '--tries' => 1, '--sleep' => 1, '--max-time' => 3600];
        }

        $name = app(SystemdWorkerBoundary::class)->prepare($runId, false);

        return ['--name' => $name, 'connection' => 'file_search_trial',
            '--queue' => 'file-search-trial-'.$runId, '--timeout' => 90, '--tries' => 1,
            '--sleep' => 1, '--max-time' => 10800, ...($oneJob ? ['--max-jobs' => 1, '--stop-when-empty' => true] : [])];
    }

    public function assertScientificJob(AdvanceScientificProcessing $job): void
    {
        $this->assertRun($job->runId);
        if (! app()->environment('testing')) {
            app(SystemdWorkerBoundary::class)->assertActive();
        }
        $profile = app(FileSearchTrial::class)->scientificProfile();
        app(FileSearchTrial::class)->assertScience($profile, publication: true);
        $queue = 'scientific-trial-'.$job->runId;
        if ($profile['limits']['job_seconds'] !== 150 || $job->timeout !== 150 || $job->tries !== 1
            || $job->connection !== 'scientific_trial' || $job->queue !== $queue
            || config('queue.connections.scientific_trial') !== [
                'driver' => 'database', 'connection' => null, 'table' => 'jobs',
                'queue' => 'scientific-trial-closed', 'retry_after' => 210, 'after_commit' => true,
            ] || ($job->job !== null && ($job->job->timeout() !== 150
                || $job->job->getConnectionName() !== 'scientific_trial' || $job->job->getQueue() !== $queue))) {
            throw new FileSearchCoordinationException('trial_worker_job_profile');
        }
    }

    public function assertJob(AdvanceFileSearchPreparation $job): void
    {
        $this->assertRun($job->runId);
        if (! app()->environment('testing')) {
            app(SystemdWorkerBoundary::class)->assertActive();
        }
        $queue = 'file-search-trial-'.$job->runId;
        if ($job->timeout !== 90 || $job->tries !== 1 || $job->connection !== 'file_search_trial' || $job->queue !== $queue
            || config('queue.connections.file_search_trial') !== [
                'driver' => 'database', 'connection' => null, 'table' => 'jobs',
                'queue' => 'file-search-trial-closed', 'retry_after' => 120, 'after_commit' => true,
            ] || ($job->job !== null && ($job->job->timeout() !== 90
                || $job->job->getConnectionName() !== 'file_search_trial' || $job->job->getQueue() !== $queue))) {
            throw new FileSearchCoordinationException('trial_worker_job_profile');
        }
    }
}
