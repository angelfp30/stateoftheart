<?php

namespace App\Console\Commands;

use App\Services\Analysis\ScientificProcessing;
use Illuminate\Console\Command;

final class RecoverScientificDispatches extends Command
{
    protected $signature = 'scientific:recover-dispatches {--limit=25}';

    protected $description = 'Recover testing-only scientific continuations without provider calls';

    public function handle(ScientificProcessing $processing): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
        if ($limit === false) {
            return self::INVALID;
        }
        $this->info('Local jobs scheduled: '.$processing->recover($limit));

        return self::SUCCESS;
    }
}
