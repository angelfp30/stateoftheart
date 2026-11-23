<?php

namespace App\Actions;

use App\Models\RunFileSearch;
use App\Services\FileSearch\FileSearchSimulation;
use App\Services\FileSearch\FileSearchStoreCreation;
use App\Services\FileSearch\LocalPreparationWork;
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
        if (FileSearchSimulation::requested()) {
            FileSearchSimulation::assertEnabled();
            $ids = RunFileSearch::query()->whereNotNull('requested_at')->whereNull('remote_store_name')
                ->where('cleanup_status', 'not_requested')->whereIn('preparation_status', ['pending', 'preparing', 'needs_review'])
                ->where(function ($query) use ($rearmUnstarted) {
                    $query->whereRaw('next_action_at <= clock_timestamp()')
                        ->orWhere(fn ($abandoned) => $abandoned->whereNotNull('lease_token')->whereRaw('lease_expires_at <= clock_timestamp()'));
                    if ($rearmUnstarted) {
                        $query->orWhere(fn ($old) => $old->where('preparation_status', 'pending')->whereNull('next_action_at')->whereNull('lease_token')
                            ->whereNotExists(DB::table('file_search_operations')->selectRaw('1')->whereColumn('file_search_operations.run_id', 'run_file_search.run_id')));
                    }
                })->orderByRaw('next_action_at ASC NULLS LAST')->orderBy('run_id')->limit($limit)->pluck('run_id');

            return $ids->sum(fn ($id) => (int) app(FileSearchStoreCreation::class)->recover($id, $rearmUnstarted));
        }
        if ($rearmUnstarted) {
            throw new LogicException('Manual rearming requires the authorized testing-only C3 flow.');
        }
        $ids = RunFileSearch::query()->whereNotNull('requested_at')->where('preparation_status', 'pending')
            ->where('cleanup_status', 'not_requested')->whereNull('lease_token')->whereNull('remote_store_name')
            ->where('next_action_at', '<=', now())->orderBy('next_action_at')->orderBy('run_id')->limit($limit)->pluck('run_id');
        $recovered = 0;
        foreach ($ids as $id) {
            $recovered += (int) app(LocalPreparationWork::class)->handle($id, recover: true);
        }

        return $recovered;
    }
}
