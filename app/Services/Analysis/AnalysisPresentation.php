<?php

namespace App\Services\Analysis;

use App\Models\AnalysisRun;
use App\Models\RunScientificProcessing;
use App\Models\RunStage;
use App\Services\FileSearch\OperationalPolicy;
use LogicException;

/** Read-only projections; the persisted coordinator remains the state authority. */
final class AnalysisPresentation
{
    public static function canStart(): bool
    {
        try {
            ScientificProfile::guard();
            OperationalPolicy::configured(config('file_search.provider_project_key'), config('file_search.operational_policy'));

            return (int) config('queue.connections.database.retry_after') > 75;
        } catch (LogicException) {
            return false;
        }
    }

    /** @return array<string, mixed> */
    public static function summary(AnalysisRun $run): array
    {
        $processing = RunScientificProcessing::query()->find($run->id);
        $stages = RunStage::query()->where('run_id', $run->id)->orderBy('position')->get();

        return [
            ...$run->only(['id', 'project_id', 'status', 'created_at', 'started_at', 'finished_at', 'error_code']),
            'web_requested_at' => $run->getAttribute('web_requested_at'),
            'preparation_status' => $run->fileSearch?->preparation_status->value,
            'processing_status' => $processing?->status,
            'completed_units' => $stages->where('state', 'completed')->count(),
            'total_units' => $stages->count(),
            'stages' => $stages->map(fn (RunStage $stage) => $stage->only(['id', 'stage', 'run_document_id', 'state', 'error_code'])),
        ];
    }
}
