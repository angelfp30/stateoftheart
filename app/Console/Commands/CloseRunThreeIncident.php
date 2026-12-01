<?php

namespace App\Console\Commands;

use App\Services\FileSearch\RunOneAdministrativeClosure;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Throwable;

final class CloseRunThreeIncident extends Command
{
    protected $signature = 'file-search:close-run-three {--inspect} {--receipt-sha256=} {--confirm=}';

    protected $description = 'Administrative run 3 closure only; no HTTP or successful scientific completion';

    public function handle(RunOneAdministrativeClosure $closure): int
    {
        try {
            Http::preventStrayRequests();
            if (! $this->option('inspect')) {
                $closure->close((string) $this->option('receipt-sha256'), (string) $this->option('confirm'), 3);
            }
            $this->line(json_encode($closure->inspect(3), JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (Throwable) {
            $this->error('administrative_closure_blocked');

            return self::FAILURE;
        }
    }
}
