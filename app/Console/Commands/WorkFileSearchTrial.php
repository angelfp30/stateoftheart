<?php

namespace App\Console\Commands;

use App\Actions\RecoverFileSearchDispatches;
use App\Actions\RequestFileSearchPreparation;
use App\Actions\RequestScientificProcessing;
use App\Models\AnalysisRun;
use App\Services\Analysis\ScientificProcessing;
use App\Services\FileSearch\FileSearchAdmission;
use App\Services\FileSearch\FileSearchTrial;
use App\Services\FileSearch\FileSearchTrialAuthorization;
use App\Services\FileSearch\FileSearchTrialEvidence;
use App\Services\FileSearch\FileSearchTrialWorker;
use App\Services\Operations\SupervisedTrialRuntime;
use App\Services\Operations\SystemdWorkerBoundary;
use App\Services\Products\ScientificProducts;
use Illuminate\Console\Command;
use Throwable;

/** Native daemon for one signed permission, inside an explicitly enabled protected CLI scope. */
class WorkFileSearchTrial extends Command
{
    protected $signature = 'file-search:trial-work {--operator=} {--action=work} {--resume} {--allow-document-chunks} {--confirm-run=} {--one-job : Stop the document daemon after one job; not a success assertion}';

    protected $description = 'Run the native Laravel daemon for one independently approved trial (closed by default)';

    public function handle(FileSearchTrialWorker $scope): int
    {
        try {
            return app(SupervisedTrialRuntime::class)->within(fn () => $this->runAuthorized($scope));
        } catch (Throwable) {
            $this->error('trial_worker_blocked');

            return self::FAILURE;
        }
    }

    private function runAuthorized(FileSearchTrialWorker $scope): int
    {
        if ($this->option('one-job') && $this->option('action') !== 'work') {
            return self::INVALID;
        }
        $authorization = FileSearchTrialAuthorization::loadReal();

        return $scope->within($authorization, (string) $this->option('operator'), function () use ($scope): int {
            // Local recovery/closure must not depend on an available provider credential.
            // Protected opt-in, signed identity and each action's existing guards still apply.
            if (! in_array($this->option('action'), ['recover', 'science-recover', 'stop', 'revoke', 'products', 'cut-a', 'cut-b'], true)) {
                app(SupervisedTrialRuntime::class)->apiKey(); // Before admission or a transport-capable action.
            }
            $run = app(FileSearchTrial::class)->runId();
            $trial = app(FileSearchTrial::class);
            switch ($this->option('action')) {
                case 'prepare':
                    $analysis = AnalysisRun::query()->findOrFail($run);
                    app(RequestFileSearchPreparation::class)->handle($analysis->project->user, $analysis);
                    if ($trial->integrated()) {
                        $profile = $trial->scientificProfile();
                        app(RequestScientificProcessing::class)->handle($analysis->project->user, $analysis, $profile['model'], $profile);
                        if ($analysis->fileSearch->preparation_status->value === 'ready') {
                            app(FileSearchTrialEvidence::class)->capture($run, 'A');
                            app(ScientificProcessing::class)->wake($run);
                        }
                    }

                    return self::SUCCESS;
                case 'cleanup':
                    $analysis = AnalysisRun::query()->findOrFail($run);
                    $result = app(FileSearchAdmission::class)->cleanup($analysis->project->user, $run,
                        (bool) $this->option('resume'), (bool) $this->option('allow-document-chunks')
                        && (string) $this->option('confirm-run') === (string) $run);

                    return in_array($result, ['advanced', 'completed'], true) ? self::SUCCESS : self::FAILURE;
                case 'science-work':
                    return $this->call('queue:work', $scope->daemonArguments($run, science: true));
                case 'science-recover':
                    if (! app()->environment('testing')) {
                        SystemdWorkerBoundary::assertStopped($run, true);
                    }
                    app(ScientificProcessing::class)->recover(1);

                    return self::SUCCESS;
                case 'products':
                    $analysis = AnalysisRun::query()->findOrFail($run);
                    app(ScientificProducts::class)->generate($analysis->project->user, $analysis);

                    return self::SUCCESS;
                case 'recover':
                    if (! app()->environment('testing')) {
                        SystemdWorkerBoundary::assertStopped($run, false);
                    }
                    app(RecoverFileSearchDispatches::class)->handle(1);

                    return self::SUCCESS;
                case 'stop':
                    if (! app()->environment('testing')) {
                        SystemdWorkerBoundary::assertStopped($run, true);
                    }
                    $trial->stopScience($run);

                    return self::SUCCESS;
                case 'revoke':
                    $trial->revoke($run);

                    return self::SUCCESS;
                case 'cut-a':
                case 'cut-b':
                    app(FileSearchTrialEvidence::class)->capture($run, $this->option('action') === 'cut-a' ? 'A' : 'B');

                    return self::SUCCESS;
                case 'work':
                    break;
                default:
                    return self::INVALID;
            }
            FileSearchTrial::entry($run);

            return $this->call('queue:work', $scope->daemonArguments($run, oneJob: (bool) $this->option('one-job')));
        });
    }
}
