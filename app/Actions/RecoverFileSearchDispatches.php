<?php

namespace App\Actions;

use App\Models\RunFileSearch;
use App\Services\FileSearch\FileSearchAdmission;
use App\Services\FileSearch\FileSearchDocumentClock;
use App\Services\FileSearch\FileSearchSimulation;
use App\Services\FileSearch\FileSearchStoreCreation;
use App\Services\FileSearch\FileSearchTrial;
use App\Services\FileSearch\LocalPreparationWork;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

class RecoverFileSearchDispatches
{
    public function handle(int $limit = 25, bool $rearmUnstarted = false): int
    {
        if ($limit < 1 || $limit > 100) {
            throw new InvalidArgumentException('Recovery batch must contain 1 to 100 requests.');
        }
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Dispatch recovery requires independent transactions.');
        }
        if (FileSearchTrial::requested()) {
            FileSearchTrial::entry(app(FileSearchTrial::class)->runId());
        }
        if (FileSearchSimulation::requested()) {
            FileSearchSimulation::assertEnabled();
            $documents = FileSearchSimulation::documentsRequested();
            if ($documents) {
                FileSearchSimulation::assertDocumentsEnabled();
            }
            $ids = RunFileSearch::query()->when(FileSearchTrial::requested(), fn ($q) => $q->whereKey(app(FileSearchTrial::class)->runId()))->whereNotNull('requested_at')
                ->where(function ($query) use ($documents) {
                    $query->whereNull('remote_store_name');
                    if ($documents) {
                        $query->orWhereNotNull('remote_store_name');
                    }
                })
                ->where('cleanup_status', 'not_requested')->whereIn('preparation_status', $documents ? ['pending', 'preparing', 'indexing', 'needs_review'] : ['pending', 'preparing', 'needs_review'])
                ->where(function ($query) use ($rearmUnstarted, $documents) {
                    $query->where('next_action_at', '<=', app(FileSearchDocumentClock::class)->now()->format('Y-m-d H:i:s.uP'))
                        ->orWhere(fn ($abandoned) => $abandoned->whereNotNull('lease_token')->where('lease_expires_at', '<=', app(FileSearchDocumentClock::class)->now()->format('Y-m-d H:i:s.uP')));
                    if ($documents) {
                        if (FileSearchSimulation::inventoryRequested()) {
                            $query->orWhere(fn (Builder $inventory) => $inventory->where('preparation_status', 'indexing')->whereNotNull('remote_store_name')
                                ->whereNull('next_action_at')->whereNull('lease_token')->whereNull('verification_checkpoint')
                                ->whereHas('documents')->whereDoesntHave('documents', fn ($document) => $document->where('status', '!=', 'active')));
                        }
                        // C3 may commit its store before the worker can schedule C4.
                        // This candidate is revalidated under physical and row locks.
                        $query->orWhere(fn (Builder $handoff) => $handoff->where('preparation_status', 'preparing')->whereNotNull('remote_store_name')
                            ->whereNull('next_action_at')->whereNull('lease_token')
                            ->where('execution_policy_snapshot->min_request_interval_seconds', FileSearchTrial::requested() ? 20 : 1)
                            ->where('execution_policy_snapshot->max_polls_per_document', 12)
                            ->where('execution_policy_snapshot->document_window_seconds', FileSearchTrial::requested() ? 600 : 300)
                            ->whereIn('execution_policy_snapshot->preparation_window_seconds', FileSearchTrial::requested() ? [7200] : (FileSearchSimulation::inventoryRequested() ? [1800, 3600] : [1800]))
                            ->whereHas('run', fn ($run) => $run->where('configuration_snapshot->indexing_profile->limits->connect_timeout_seconds', 5)
                                ->where('configuration_snapshot->indexing_profile->limits->request_timeout_seconds', 15))
                            ->whereDoesntHave('documents', fn ($document) => $document->where('status', '!=', 'pending'))
                            ->whereDoesntHave('operations', fn ($operation) => $operation->whereNotNull('run_document_id')));
                    }
                    if ($rearmUnstarted) {
                        $query->orWhere(fn ($old) => $old->where('preparation_status', 'pending')->whereNull('next_action_at')->whereNull('lease_token')
                            ->whereNotExists(DB::table('file_search_operations')->selectRaw('1')->whereColumn('file_search_operations.run_id', 'run_file_search.run_id')));
                    }
                })->orderByRaw('next_action_at ASC NULLS LAST')->orderBy('run_id')->limit($limit)->pluck('run_id');

            return $ids->sum(fn (int $id) => (int) (RunFileSearch::query()->findOrFail($id)->remote_store_name !== null
                ? app(FileSearchAdmission::class)->scheduleDocuments($id, recover: true)
                : app(FileSearchStoreCreation::class)->recover($id, $rearmUnstarted)));
        }
        if ($rearmUnstarted) {
            throw new LogicException('Manual rearming requires the authorized testing-only C3 flow.');
        }
        $ids = RunFileSearch::query()->when(FileSearchTrial::requested(), fn ($q) => $q->whereKey(app(FileSearchTrial::class)->runId()))->whereNotNull('requested_at')->where('preparation_status', 'pending')
            ->where('cleanup_status', 'not_requested')->whereNull('lease_token')->whereNull('remote_store_name')
            ->where('next_action_at', '<=', now())->orderBy('next_action_at')->orderBy('run_id')->limit($limit)->pluck('run_id');
        $recovered = 0;
        foreach ($ids as $id) {
            $recovered += (int) app(LocalPreparationWork::class)->handle($id, recover: true);
        }

        return $recovered;
    }
}
