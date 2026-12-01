<?php

namespace App\Console\Commands;

use App\Services\FileSearch\FileSearchTrialAuthorization;
use App\Services\FileSearch\FileSearchTrialWorker;
use App\Services\Operations\SupervisedTrialRuntime;
use App\Services\Operations\WebAnalysisExecution;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Throwable;

/** No credential/HTTP: admission, observation and local products under the existing CLI authority. */
final class StepWebAnalysis extends Command
{
    protected $signature = 'file-search:web-step {--run=} {--authorization-sha256=} {--operator=} {--phase=wait}';

    protected $description = 'One bounded routing step for a preapproved web request; closed by default';

    public function handle(): int
    {
        try {
            Http::preventStrayRequests();
            $run = filter_var($this->option('run'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $hash = (string) $this->option('authorization-sha256');
            if ($run === false || preg_match('/\A[0-9a-f]{64}\z/', $hash) !== 1) {
                throw new \RuntimeException('web_execution_input');
            }
            $result = app(SupervisedTrialRuntime::class)->within(function () use ($run, $hash): string {
                $router = app(WebAnalysisExecution::class);
                $observed = $router->observe($run, $hash, (string) $this->option('phase'));
                if ($observed !== null) {
                    return $observed;
                }

                return app(FileSearchTrialWorker::class)->within(FileSearchTrialAuthorization::loadReal(),
                    (string) $this->option('operator'), fn () => $router->step($run, $hash));
            });
            $this->line($result);

            return self::SUCCESS;
        } catch (Throwable) {
            $this->line('halt');

            return self::FAILURE;
        }
    }
}
