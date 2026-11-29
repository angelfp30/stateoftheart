<?php

namespace App\Console\Commands;

use App\Actions\CreateAnalysisRun;
use App\Models\Project;
use App\Models\User;
use App\Services\Analysis\AnalysisConfiguration;
use Illuminate\Console\Command;
use Throwable;

/** Local inputs only. Creates no permit, admission, job or remote operation. */
final class CreateIntegratedTrialInput extends Command
{
    protected $signature = 'file-search:trial-input {project} {--owner=} {--document=*} {--key=}';

    protected $description = 'Freeze normal owned AnalysisRun inputs for later independent approval';

    public function handle(CreateAnalysisRun $create): int
    {
        try {
            $project = Project::query()->findOrFail((int) $this->argument('project'));
            $owner = User::query()->findOrFail((int) $this->option('owner'));
            $configuration = AnalysisConfiguration::defaults(2);
            $configuration['indexing_enabled'] = true;
            $configuration['indexing_profile']['limits']['connect_timeout_seconds'] = 5;
            $configuration['indexing_profile']['limits']['request_timeout_seconds'] = 15;
            $run = $create->handle($owner, $project, array_values(array_map(intval(...), $this->option('document'))),
                (string) $this->option('key'), $configuration);
            $this->line('run='.$run->id.' input_sha256='.$run->input_fingerprint);

            return self::SUCCESS;
        } catch (Throwable) {
            $this->error('trial_input_blocked');

            return self::FAILURE;
        }
    }
}
