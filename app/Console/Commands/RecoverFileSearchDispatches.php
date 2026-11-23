<?php

namespace App\Console\Commands;

use App\Actions\RecoverFileSearchDispatches as Recover;
use Illuminate\Console\Command;

class RecoverFileSearchDispatches extends Command
{
    protected $signature = 'file-search:recover-dispatches {--limit=25} {--rearm-unstarted : Explicitly include unstarted C2 requests in the testing-only C3 flow}';

    protected $description = 'Recover a bounded batch of lost local File Search jobs (no provider calls)';

    public function handle(Recover $recover): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
        if ($limit === false) {
            $this->error('Limit must be between 1 and 100.');

            return self::INVALID;
        }
        $this->info('Local jobs scheduled: '.$recover->handle($limit, rearmUnstarted: (bool) $this->option('rearm-unstarted')));

        return self::SUCCESS;
    }
}
