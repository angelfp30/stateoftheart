<?php

namespace App\Actions;

use App\Enums\AnalysisRunStatus;
use App\Models\AnalysisRun;
use App\Models\Project;
use App\Models\User;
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
            $current->transitionTo($next, $errorCode);
            $current->save();

            return $current;
        });
    }
}
