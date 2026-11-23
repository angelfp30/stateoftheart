<?php

namespace App\Actions;

use App\Models\RunFileSearch;
use App\Services\FileSearch\LocalPreparationWork;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

class RecoverFileSearchDispatches
{
    public function handle(int $limit = 25): int
    {
        if ($limit < 1 || $limit > 100) {
            throw new InvalidArgumentException('Recovery batch must contain 1 to 100 requests.');
        }
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Dispatch recovery requires independent transactions.');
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
