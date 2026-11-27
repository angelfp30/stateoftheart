<?php

namespace App\Jobs;

use App\Services\Analysis\ScientificProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class AdvanceScientificProcessing implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(public readonly int $runId, public readonly int $generation)
    {
        $this->onConnection('database')->afterCommit();
    }

    public function handle(ScientificProcessing $processing): void
    {
        $processing->advance($this->runId, $this->generation);
    }
}
