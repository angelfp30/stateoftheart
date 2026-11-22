<?php

namespace Tests\Support;

use App\Actions\CreateAnalysisRun;
use App\Enums\FileSearchOperationState;
use App\Models\FileSearchOperation;
use App\Models\RunFileSearch;
use App\Models\RunFileSearchDocument;
use App\Services\Analysis\AnalysisConfiguration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class FileSearchFixtures
{
    public static function preparation(): RunFileSearch
    {
        $project = AnalysisRunFixtures::project();
        $run = app(CreateAnalysisRun::class)->handle($project->user, $project, AnalysisRunFixtures::ids($project), (string) Str::uuid(), AnalysisConfiguration::defaults(2));

        return DB::transaction(function () use ($run): RunFileSearch {
            $preparation = (new RunFileSearch)->forceFill(['run_id' => $run->id, 'correlation_key' => (string) Str::uuid()]);
            $preparation->save();
            foreach ($run->runDocuments as $selected) {
                (new RunFileSearchDocument)->forceFill([
                    'run_document_id' => $selected->id, 'run_id' => $run->id, 'correlation_key' => (string) Str::uuid(),
                ])->save();
            }

            return $preparation;
        });
    }

    public static function intent(RunFileSearch $preparation, ?int $documentId = null): FileSearchOperation
    {
        $intent = (new FileSearchOperation)->forceFill([
            'event_key' => (string) Str::uuid(), 'run_id' => $preparation->run_id, 'run_document_id' => $documentId,
            'subject_key' => $documentId === null ? 'store' : 'document:'.$documentId,
            'kind' => $documentId === null ? 'create_store' : 'start_upload',
            'state' => 'prepared', 'request_fingerprint' => hash('sha256', 'synthetic-request'),
        ]);
        $intent->save();

        return $intent;
    }

    public static function observe(FileSearchOperation $intent, FileSearchOperationState $state): FileSearchOperation
    {
        return DB::transaction(function () use ($intent, $state): FileSearchOperation {
            $event = (new FileSearchOperation)->forceFill([
                'event_key' => (string) Str::uuid(), 'run_id' => $intent->run_id,
                'run_document_id' => $intent->run_document_id, 'intent_id' => $intent->id,
                'subject_key' => $intent->getAttribute('subject_key'), 'kind' => $intent->kind, 'state' => $state,
                'error_code' => in_array($state, [FileSearchOperationState::Uncertain, FileSearchOperationState::Rejected], true) ? 'synthetic_failure' : null,
            ]);
            $event->save();

            return $event;
        });
    }
}
