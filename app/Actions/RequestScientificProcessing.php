<?php

namespace App\Actions;

use App\Models\AnalysisRun;
use App\Models\RunScientificProcessing;
use App\Models\User;
use App\Services\Analysis\ScientificProcessing;

final class RequestScientificProcessing
{
    /** @param array<string,mixed>|null $profile */
    public function handle(User $owner, AnalysisRun $run, string $model, ?array $profile = null): RunScientificProcessing
    {
        return app(ScientificProcessing::class)->request($owner, $run, $model, $profile);
    }
}
