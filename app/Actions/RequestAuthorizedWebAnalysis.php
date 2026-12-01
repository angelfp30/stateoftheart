<?php

namespace App\Actions;

use App\Enums\DocumentStatus;
use App\Enums\PdfStructureStatus;
use App\Models\AnalysisRun;
use App\Models\Project;
use App\Models\RunFileSearch;
use App\Models\RunStage;
use App\Models\User;
use App\Services\FileSearch\RunOneAdministrativeClosure;
use App\Services\Operations\WebAnalysisApproval;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use RuntimeException;

/** Durable intent only. FPM never admits coordinator work or dispatches a transport job. */
final class RequestAuthorizedWebAnalysis
{
    /** @param list<int> $documents */
    public function handle(User $owner, Project $project, array $documents, ?int $expectedRun = null): AnalysisRun
    {
        Gate::forUser($owner)->authorize('create', [AnalysisRun::class, $project]);

        $approval = app(WebAnalysisApproval::class)->read();
        $run = $approval['run'];
        Gate::forUser($owner)->authorize('transition', $run);
        $selected = $documents;
        $canonical = array_column($approval['manifest']['documents'], 'document_id');
        sort($selected);
        sort($canonical);
        if ($run->project_id !== $project->id || $selected !== $canonical || ($expectedRun !== null && $expectedRun !== $run->id)) {
            throw new RuntimeException('web_analysis_selection');
        }
        // Reuse all normal eligibility, physical identity and idempotency checks. No new run.
        app(CreateAnalysisRun::class)->handle($owner, $project,
            array_column($approval['manifest']['documents'], 'document_id'), $run->idempotency_key, $run->configuration_snapshot);

        return DB::transaction(function () use ($owner, $run, $approval) {
            // One global web admission, ordered before project/run row locks.
            DB::select('select pg_advisory_xact_lock(1937006964, 1)');
            Project::query()->whereKey($run->project_id)->lockForUpdate()->firstOrFail();
            $current = AnalysisRun::query()->whereKey($run->id)->lockForUpdate()->firstOrFail();
            Gate::forUser($owner)->authorize('transition', $current);
            if ($current->getAttribute('web_requested_at') !== null) {
                if ($current->getAttribute('web_authorization_sha256') !== $approval['hash']) {
                    throw new RuntimeException('web_analysis_binding');
                }

                return $current;
            }
            foreach ($current->runDocuments()->with('document')->get() as $selectedDocument) {
                $document = $selectedDocument->document;
                if ($document === null || $document->status !== DocumentStatus::Stored
                    || $document->pdf_structure_status !== PdfStructureStatus::ValidByLocalParser
                    || $document->sha256 !== $selectedDocument->sha256_snapshot || $document->size !== $selectedDocument->size_snapshot) {
                    throw new RuntimeException('web_analysis_selection');
                }
            }
            if (now()->getTimestamp() >= (new \DateTimeImmutable($approval['manifest']['issued_at']))->getTimestamp() + $approval['manifest']['windows']['preparation']
                || $current->status->value !== 'queued' || $current->fileSearch !== null
                || AnalysisRun::query()->whereNotNull('web_requested_at')->whereIn('status', ['queued', 'running', 'interrupted'])->exists()
                || RunStage::query()->where('state', 'uncertain')->exists()
                || RunFileSearch::query()->where('cleanup_status', '!=', 'completed')->get()
                    ->contains(fn ($p) => ! app(RunOneAdministrativeClosure::class)->verified($p))
                || app(WebAnalysisApproval::class)->read()['hash'] !== $approval['hash']) {
                throw new RuntimeException('web_analysis_unavailable');
            }
            $current->forceFill(['web_requested_at' => now(), 'web_authorization_sha256' => $approval['hash']])->save();

            return $current;
        });
    }
}
