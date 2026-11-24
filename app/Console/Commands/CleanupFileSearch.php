<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\FileSearch\FileSearchAdmission;
use App\Services\FileSearch\FileSearchCoordinationException;
use Illuminate\Console\Command;
use Throwable;

class CleanupFileSearch extends Command
{
    protected $signature = 'file-search:cleanup {run} {--user= : Application actor; not operator authentication} {--resume} {--allow-document-chunks} {--confirm-run=}';

    protected $description = 'Advance manual testing-only File Search cleanup by at most one simulated HTTP request';

    public function handle(FileSearchAdmission $admission): int
    {
        $run = filter_var($this->argument('run'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $actor = filter_var($this->option('user'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($run === false || $actor === false) {
            $this->error('A positive run and application user are required.');

            return self::INVALID;
        }
        try {
            $user = User::query()->findOrFail($actor);
            $result = $admission->cleanup($user, $run, (bool) $this->option('resume'),
                (bool) $this->option('allow-document-chunks') && (string) $this->option('confirm-run') === (string) $run);
            $this->info('Cleanup: '.$result);

            return in_array($result, ['completed', 'advanced'], true) ? self::SUCCESS : self::FAILURE;
        } catch (Throwable $exception) {
            $this->error($exception instanceof FileSearchCoordinationException ? $exception->reason : 'cleanup_blocked');

            return self::FAILURE;
        }
    }
}
