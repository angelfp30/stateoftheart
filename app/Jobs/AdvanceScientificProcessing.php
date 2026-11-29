<?php

namespace App\Jobs;

use App\Models\RunScientificProcessing;
use App\Services\Analysis\ScientificProcessing;
use App\Services\Analysis\ScientificProfile;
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
        $this->onConnection('database')->afterCommit();
    }

    public function handle(ScientificProcessing $processing): void
    {
        $processing->advance($this->runId, $this->generation);
    }
}
