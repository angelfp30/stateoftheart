<?php

namespace App\Console\Commands;

use App\Actions\RecoverFileSearchDispatches;
use App\Actions\RequestFileSearchPreparation;
use App\Models\AnalysisRun;
use App\Services\FileSearch\FileSearchAdmission;
use App\Services\FileSearch\FileSearchTrial;
use App\Services\FileSearch\FileSearchTrialAuthorization;
use App\Services\FileSearch\FileSearchTrialEvidence;
use App\Services\FileSearch\FileSearchTrialWorker;
use Illuminate\Console\Command;
use Throwable;

/** Native Laravel daemon integration only. Operational approval is deliberately absent. */
class WorkFileSearchTrial extends Command
{
    protected $signature = 'file-search:trial-work {--operator=} {--action=work} {--resume} {--allow-document-chunks} {--confirm-run=}';

    protected $description = 'Run the native Laravel daemon for one independently approved trial (currently locked)';

    public function handle(FileSearchTrialWorker $scope): int
    {
        try {
            $authorization = FileSearchTrialAuthorization::loadReal();

            return $scope->within($authorization, (string) $this->option('operator'), function (): int {
                $run = app(FileSearchTrial::class)->runId();
                $trial = app(FileSearchTrial::class);
                switch ($this->option('action')) {
                    case 'prepare':
                        $analysis = AnalysisRun::query()->findOrFail($run);
                        app(RequestFileSearchPreparation::class)->handle($analysis->project->user, $analysis);

                        return self::SUCCESS;
                    case 'cleanup':
                        $analysis = AnalysisRun::query()->findOrFail($run);
                        $result = app(FileSearchAdmission::class)->cleanup($analysis->project->user, $run,
                            (bool) $this->option('resume'), (bool) $this->option('allow-document-chunks')
                            && (string) $this->option('confirm-run') === (string) $run);

                        return in_array($result, ['advanced', 'completed'], true) ? self::SUCCESS : self::FAILURE;
                    case 'recover':
                        app(RecoverFileSearchDispatches::class)->handle(1);

                        return self::SUCCESS;
                    case 'stop':
                        $trial->stopPreparation($run);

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

                return $this->call('queue:work', ['connection' => 'file_search_trial',
                    '--queue' => 'file-search-trial-'.$run, '--timeout' => 90, '--tries' => 1,
                    '--sleep' => 1, '--max-time' => 10800]);
            });
        } catch (Throwable) {
            $this->error('trial_worker_blocked');

            return self::FAILURE;
        }
    }
}
