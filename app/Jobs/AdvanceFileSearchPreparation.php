<?php

namespace App\Jobs;

use App\Models\RunFileSearch;
use App\Services\Analysis\ScientificProcessing;
use App\Services\FileSearch\FileSearchAdmission;
use App\Services\FileSearch\FileSearchSimulation;
use App\Services\FileSearch\FileSearchStoreCreation;
use App\Services\FileSearch\FileSearchTrial;
use App\Services\FileSearch\FileSearchTrialEvidence;
use App\Services\FileSearch\FileSearchTrialWorker;
use App\Services\FileSearch\LocalPreparationWork;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class AdvanceFileSearchPreparation implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(public readonly int $runId)
    {
        if (FileSearchTrial::requested()) {
            $this->timeout = 90;
            $this->onConnection(app(FileSearchTrial::class)->signed() ? 'file_search_trial' : 'file_search_trial_simulation');
            if (app(FileSearchTrial::class)->signed()) {
                $this->onQueue('file-search-trial-'.$this->runId);
            }
        }
    }

    public function handle(LocalPreparationWork $work): void
    {
        if (app(FileSearchTrial::class)->signed()) {
            app(FileSearchTrialWorker::class)->assertJob($this);
        }
        FileSearchTrial::entry($this->runId);
        if (FileSearchSimulation::documentsRequested() && RunFileSearch::query()->whereKey($this->runId)->whereNotNull('remote_store_name')->exists()) {
            app(FileSearchAdmission::class)->advanceDocument($this->runId);
            if (app(FileSearchTrial::class)->signed() && RunFileSearch::query()->findOrFail($this->runId)->preparation_status->value === 'ready') {
                app(FileSearchTrialEvidence::class)->capture($this->runId, 'A');
            }

            app(ScientificProcessing::class)->wake($this->runId);

            return;
        }
        if (FileSearchSimulation::requested()) {
            $created = app(FileSearchStoreCreation::class)->handle($this->runId);
            if ($created && FileSearchSimulation::documentsRequested()) {
                app(FileSearchAdmission::class)->scheduleDocuments($this->runId);
            }
        } else {
            $work->handle($this->runId);
        }
    }
}
