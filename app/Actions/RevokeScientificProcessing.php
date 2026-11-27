<?php

namespace App\Actions;

use App\Enums\AnalysisRunStatus;
use App\Models\AnalysisRun;
use App\Models\User;
use App\Services\Analysis\ScientificProcessing;
use App\Services\Analysis\ScientificProfile;
use Illuminate\Support\Facades\Gate;

final class RevokeScientificProcessing
{
    public function handle(User $owner, AnalysisRun $run): void
    {
        ScientificProfile::guard();
        app(ScientificProcessing::class)->independent();
        app(ScientificProcessing::class)->locked($run->id, function ($current, $preparation, $processing) use ($owner): void {
            Gate::forUser($owner)->authorize('transition', $current);
            if ($processing === null || $processing->revoked_at !== null) {
                return;
            }
            app(ScientificProcessing::class)->stopLocked($current, true);
            if ($current->status === AnalysisRunStatus::Running) {
                $current->transitionTo(AnalysisRunStatus::Interrupted, 'scientific_revoked');
                $current->save();
            } elseif ($current->status === AnalysisRunStatus::Queued) {
                $current->transitionTo(AnalysisRunStatus::Cancelled);
                $current->save();
            }
        });
    }
}
