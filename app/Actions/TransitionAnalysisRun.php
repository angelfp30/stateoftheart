<?php

namespace App\Actions;

use App\Enums\AnalysisRunStatus;
use App\Models\AnalysisRun;
use App\Models\FileSearchProviderControl;
use App\Models\Project;
use App\Models\RunFileSearch;
use App\Models\RunScientificProcessing;
use App\Models\User;
use App\Services\Analysis\ScientificProcessing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use LogicException;

class TransitionAnalysisRun
{
    public function handle(User $user, AnalysisRun $run, AnalysisRunStatus $expected, AnalysisRunStatus $next, ?string $errorCode = null): AnalysisRun
    {
        Gate::forUser($user)->authorize('transition', $run);

        return DB::transaction(function () use ($user, $run, $expected, $next, $errorCode): AnalysisRun {
            Project::query()->whereKey($run->project_id)->lockForUpdate()->firstOrFail();
            $current = AnalysisRun::query()->whereKey($run->id)->lockForUpdate()->firstOrFail();
            Gate::forUser($user)->authorize('transition', $current);
            if ($current->status !== $expected) {
                throw new LogicException('The analysis state changed concurrently.');
            }
            $preparation = RunFileSearch::query()->whereKey($current->id)->lockForUpdate()->first();
            if ($preparation !== null) {
                FileSearchProviderControl::query()->whereKey($preparation->getAttribute('provider_project_key'))->lockForUpdate()->first();
            }
            if (RunScientificProcessing::query()->whereKey($current->id)->exists()) {
                if (! in_array($next, [AnalysisRunStatus::Cancelled, AnalysisRunStatus::Failed], true)) {
                    throw new LogicException('Integrated transitions belong to the scientific coordinator; P5/P6 are pending.');
                }
                app(ScientificProcessing::class)->stopLocked($current, false);
            }
            $current->transitionTo($next, $errorCode);
            $current->save();
            if ($next === AnalysisRunStatus::Failed && ($scientific = RunScientificProcessing::query()->whereKey($current->id)->first()) !== null) {
                $scientific->forceFill(['status' => 'failed', 'error_code' => $errorCode])->save();
            }

            return $current;
        });
    }
}
