<?php

namespace App\Jobs;

use App\Services\FileSearch\FileSearchSimulation;
use App\Services\FileSearch\FileSearchStoreCreation;
use App\Services\FileSearch\LocalPreparationWork;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class AdvanceFileSearchPreparation implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(public readonly int $runId) {}

    public function handle(LocalPreparationWork $work): void
    {
        if (FileSearchSimulation::requested()) {
            app(FileSearchStoreCreation::class)->handle($this->runId);
        } else {
            $work->handle($this->runId);
        }
    }
}
