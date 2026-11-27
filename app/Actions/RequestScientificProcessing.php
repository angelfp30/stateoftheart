<?php

namespace App\Actions;

use App\Models\AnalysisRun;
use App\Models\RunScientificProcessing;
use App\Models\User;
use App\Services\Analysis\ScientificProcessing;

final class RequestScientificProcessing
{
    public function handle(User $owner, AnalysisRun $run, string $model): RunScientificProcessing
    {
        return app(ScientificProcessing::class)->request($owner, $run, $model);
    }
}
