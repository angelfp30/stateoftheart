<?php

namespace App\Services\Operations;

use App\Actions\RequestFileSearchPreparation;
use App\Actions\RequestScientificProcessing;
use App\Models\AnalysisRun;
use App\Models\RunScientificProcessing;
use App\Models\RunStage;
use App\Services\FileSearch\FileSearchTrial;
use App\Services\FileSearch\FileSearchTrialEvidence;
use App\Services\FileSearch\FileSearchTrialWorker;
use App\Services\Products\ScientificProducts;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Finite routing over canonical coordinators, not a replacement pipeline or recovery engine. */
final class WebAnalysisExecution
{
    /** Poll without attaching the trial or touching its append-only ledger while jobs run.
     * The phase is supplied only by the administrator-owned finite supervisor.
     */
    public function observe(int $runId, string $hash, string $phase): ?string
    {
        $approval = app(WebAnalysisApproval::class)->read();
        $run = $approval['run'];
        if ($run->id !== $runId || ! hash_equals($hash, $approval['hash'])
            || ! in_array($phase, ['wait', 'document', 'science'], true)
            || ($run->getAttribute('web_requested_at') !== null && $run->getAttribute('web_authorization_sha256') !== $hash)
            || ! in_array($run->status->value, ['queued', 'running', 'completed'], true)) {
            throw new RuntimeException('web_execution_binding');
        }
        $p = $run->fileSearch;
        $science = RunScientificProcessing::query()->find($runId);
        if ($phase === 'wait') {
            if ($p !== null || $science !== null) {
                throw new RuntimeException('web_execution_review'); // No takeover/restart of admitted work.
            }

            return $run->getAttribute('web_requested_at') === null ? 'wait' : null;
        }
        if ($run->getAttribute('web_requested_at') === null || $p === null || $science === null
            || $p->cleanup_status->value !== 'not_requested'
            || ! in_array($p->preparation_status->value, ['pending', 'preparing', 'indexing', 'ready'], true)
            || $p->providerControl?->getAttribute('pause_code') !== null
            || ! in_array($science->status, ['waiting', 'active', 'completed'], true)
            || ($science->snapshot['authorization_ref'] ?? null) !== $hash
            || RunStage::query()->where('run_id', $runId)->where('state', 'uncertain')->exists()) {
            throw new RuntimeException('web_execution_review');
        }
        if ($phase === 'document') {
            return $p->preparation_status->value === 'ready' && $p->getAttribute('lease_token') === null
                && ! DB::table('jobs')->where('queue', 'file-search-trial-'.$runId)->exists() ? null : 'busy';
        }
        if ($p->preparation_status->value !== 'ready') {
            throw new RuntimeException('web_execution_review');
        }

        return $science->status === 'completed' && $science->lease_token === null
            && ! DB::table('jobs')->where('queue', 'scientific-trial-'.$runId)->exists() ? null : 'busy';
    }

    public function step(int $runId, string $hash): string
    {
        app(FileSearchTrialWorker::class)->assertRun($runId);
        $approval = app(WebAnalysisApproval::class)->read();
        $trial = app(FileSearchTrial::class);
        $run = AnalysisRun::query()->findOrFail($runId);
        if ($approval['run']->id !== $runId || ! hash_equals($hash, $approval['hash']) || $trial->authorizationHash() !== $hash) {
            throw new RuntimeException('web_execution_binding');
        }
        if ($run->getAttribute('web_requested_at') === null) {
            return 'wait';
        }
        if ($run->getAttribute('web_authorization_sha256') !== $hash
            || ! in_array($run->status->value, ['queued', 'running', 'completed'], true)
            || RunStage::query()->where('run_id', $runId)->where('state', 'uncertain')->exists()) {
            throw new RuntimeException('web_execution_review');
        }
        $p = $run->fileSearch;
        if ($p === null) {
            $p = app(RequestFileSearchPreparation::class)->handle($run->project->user, $run);
        }
        if ($p->cleanup_status->value !== 'not_requested'
            || ! in_array($p->preparation_status->value, ['pending', 'preparing', 'indexing', 'ready'], true)
            || $p->providerControl?->getAttribute('pause_code') !== null) {
            throw new RuntimeException('web_execution_review');
        }
        $science = RunScientificProcessing::query()->find($runId);
        if ($science === null) {
            $profile = $trial->scientificProfile();
            $science = app(RequestScientificProcessing::class)->handle($run->project->user, $run, $profile['model'], $profile);
        }
        if (! in_array($science->status, ['waiting', 'active', 'completed'], true)) {
            throw new RuntimeException('web_execution_review');
        }
        if ($p->preparation_status->value !== 'ready') {
            return 'document';
        }
        // Do not switch/stop the document unit while its last native delivery is in flight.
        if (DB::table('jobs')->where('queue', 'file-search-trial-'.$runId)->exists() || $p->getAttribute('lease_token') !== null) {
            return 'document';
        }
        // The native documentary job alone captures A and wakes science. Repeating wake
        // would fence generations and postpone scheduling on each observation.
        app(FileSearchTrialEvidence::class)->assertCutA($runId);
        $trial->assertScience($trial->scientificProfile(), publication: true);
        if ($science->status !== 'completed') {
            return 'science';
        }
        if ($run->fresh()->status->value !== 'completed' || $science->lease_token !== null
            || DB::table('jobs')->where('queue', 'scientific-trial-'.$runId)->exists()) {
            return 'science';
        }
        $products = app(ScientificProducts::class);
        $products->generate($run->project->user, $run);
        foreach (['state-of-the-art.docx', 'reports.html', 'reports.json'] as $name) {
            $products->read($run->project->user, $run, $name);
        }

        return 'done';
    }
}
