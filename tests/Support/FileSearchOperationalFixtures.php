<?php

namespace Tests\Support;

use App\Actions\CreateAnalysisRun;
use App\Models\FileSearchProviderControl;
use App\Models\RunFileSearch;
use App\Models\RunFileSearchDocument;
use App\Services\Analysis\AnalysisConfiguration;
use App\Services\FileSearch\OperationalPolicy;
use Illuminate\Support\Str;

final class FileSearchOperationalFixtures
{
    public static function policy(): array
    {
        // Synthetic test capacity, not an approved production policy.
        return array_replace(OperationalPolicy::defaults(), [
            'min_request_interval_seconds' => 30, 'max_requests_per_window' => 1000,
            'request_window_seconds' => 3600, 'max_requests_per_preparation' => 100,
            'max_polls_per_document' => 5, 'max_pages_per_verification' => 10,
            'document_window_seconds' => 60, 'preparation_window_seconds' => 3600,
            'max_input_bytes' => 1048576, 'cleanup_request_reserve' => 20,
        ]);
    }

    public static function control(string $key = 'projects/123456789012'): FileSearchProviderControl
    {
        $control = new FileSearchProviderControl;
        $control->forceFill(['provider_project_key' => $key, 'policy_snapshot' => self::policy()])->save();

        return $control;
    }

    public static function preparation(?FileSearchProviderControl $control = null): RunFileSearch
    {
        $control ??= self::control();
        $project = AnalysisRunFixtures::project();
        $configuration = AnalysisConfiguration::defaults(2);
        $configuration['indexing_enabled'] = true;
        $run = app(CreateAnalysisRun::class)->handle($project->user, $project, AnalysisRunFixtures::ids($project), (string) Str::uuid(), $configuration);
        $preparation = new RunFileSearch;
        $requested = now();
        $preparation->forceFill([
            'run_id' => $run->id, 'correlation_key' => (string) Str::uuid(),
            'provider_project_key' => $control->getKey(), 'requested_by_user_id' => $project->user_id,
            'requested_at' => $requested, 'created_at' => $requested, 'execution_policy_snapshot' => self::policy(),
        ])->save();
        foreach ($run->runDocuments as $document) {
            (new RunFileSearchDocument)->forceFill(['run_document_id' => $document->id, 'run_id' => $run->id, 'correlation_key' => (string) Str::uuid()])->save();
        }

        return $preparation;
    }

    public static function checkpoint(): array
    {
        return [
            'version' => 1, 'phase' => 'inventory', 'started_at' => '2026-11-23T00:00:00Z',
            'next_position' => 1, 'seen_run_document_ids' => [],
            'next_page_token' => 'synthetic-pagination-capability',
            'seen_page_token_hashes' => [hash('sha256', 'synthetic-pagination-capability')],
            'page_count' => 1, 'last_checked_at' => '2026-11-23T00:00:01Z',
        ];
    }
}
