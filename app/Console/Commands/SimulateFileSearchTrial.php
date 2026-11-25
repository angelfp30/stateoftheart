<?php

namespace App\Console\Commands;

use App\Jobs\AdvanceFileSearchPreparation;
use App\Models\RunFileSearch;
use App\Services\FileSearch\FileSearchAdmission;
use App\Services\FileSearch\FileSearchCoordinationException;
use App\Services\FileSearch\FileSearchTrial;
use App\Services\FileSearch\LocalPreparationWork;
use Illuminate\Console\Command;
use Throwable;

/** No issuer, no live mode, no arbitrary manifest path or remote resource arguments. */
class SimulateFileSearchTrial extends Command
{
    protected $signature = 'file-search:trial-simulation {run} {--user=} {--operator=} {--manifest-sha256=} {--action=inspect} {--resume} {--allow-document-chunks} {--confirm-run=}';

    protected $description = 'Rehearse a previously issued testing-only trial with HTTP fakes; never authorize live traffic';

    public function handle(FileSearchTrial $trial, FileSearchAdmission $admission, LocalPreparationWork $work): int
    {
        try {
            $runId = filter_var($this->argument('run'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($runId === false) {
                return self::INVALID;
            }
            $trial->attachSimulation($runId, (string) $this->option('operator'), (string) $this->option('manifest-sha256'));
            $preparation = RunFileSearch::query()->findOrFail($runId);
            $owner = $preparation->run->project->user;
            if ((string) $this->option('user') !== (string) $owner->id) {
                throw new FileSearchCoordinationException('trial_actor');
            }
            switch ($this->option('action')) {
                case 'advance':
                    (new AdvanceFileSearchPreparation($runId))->handle($work);
                    break;
                case 'cleanup':
                    $result = $admission->cleanup($owner, $runId, (bool) $this->option('resume'),
                        (bool) $this->option('allow-document-chunks') && (string) $this->option('confirm-run') === (string) $runId);
                    $this->info('Cleanup: '.$result);
                    if ($result === 'completed') {
                        return self::SUCCESS;
                    }
                    if ($result !== 'advanced') {
                        return self::FAILURE;
                    }
                    break;
                case 'stop':
                    $trial->stopPreparation($runId);
                    break;
                case 'revoke':
                    $trial->revoke($runId);
                    $this->info('Trial: revoked');

                    return self::SUCCESS;
                case 'inspect':
                    break;
                default:
                    return self::INVALID;
            }
            $this->info('Trial: '.$trial->inspect($runId));

            return self::SUCCESS;
        } catch (Throwable $exception) {
            $this->error($exception instanceof FileSearchCoordinationException ? $exception->reason : 'trial_blocked');

            return self::FAILURE;
        }
    }
}
