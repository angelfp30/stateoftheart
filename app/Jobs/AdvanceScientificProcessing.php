<?php

namespace App\Jobs;

use App\Models\RunScientificProcessing;
use App\Services\Analysis\ScientificProcessing;
use App\Services\Analysis\ScientificProfile;
use App\Services\FileSearch\FileSearchTrialWorker;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class AdvanceScientificProcessing implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(public readonly int $runId, public readonly int $generation)
    {
        $profile = RunScientificProcessing::query()->find($runId)?->snapshot;
        if ($profile !== null && ScientificProfile::provider($profile)) {
            ScientificProfile::assertCompatible($profile);
            $this->timeout = $profile['limits']['job_seconds'];
        }
        $signed = ($profile['authorization_ref'] ?? null) !== null;
        $this->onConnection($signed ? 'scientific_trial' : 'database')->afterCommit();
        if ($signed) {
            $this->onQueue('scientific-trial-'.$runId);
        }
    }

    public function handle(ScientificProcessing $processing): void
    {
        if ((RunScientificProcessing::query()->find($this->runId)?->snapshot['authorization_ref'] ?? null) !== null) {
            app(FileSearchTrialWorker::class)->assertScientificJob($this);
        }
        $processing->advance($this->runId, $this->generation);
    }
}
