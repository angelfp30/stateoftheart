<?php

namespace App\Console\Commands;

use App\Services\Gemini\FileSearchProbe;
use Illuminate\Console\Command;
use RuntimeException;

final class ProbeGeminiFileSearch extends Command
{
    protected $signature = 'gemini:file-search-probe
        {--run= : Existing private probe UUID}
        {--real : Request real execution; disabled by default}
        {--authorize= : Explicit authorization matching the run UUID}
        {--cleanup : Clean only resources recorded by this run}
        {--model= : Approved candidate, with no automatic fallback}
        {--profile= : Immutable probe profile: full (default) or smoke}
        {--abandon= : Explicit ABANDON:<UUID> confirmation; does not clean remotely}
        {--actor= : Operator authorizing the local administrative decision}
        {--reason= : Reason acknowledging the recorded failure or unknown remote outcome and usage}
        {--cancel-query= : Registered query to cancel or reconcile by GET}
        {--confirm-cancel= : Explicit CANCEL:<UUID>:<query> confirmation}
        {--accept-failure= : Accept a registered isolation-A or json-encoding RESOURCE_EXHAUSTED; local action}
        {--confirm-failure= : Explicit ACCEPT-FAILURE:<UUID>:<query> confirmation}
        {--close-partial= : Explicit CLOSE-PARTIAL:<UUID> confirmation; local closure without HTTP}
        {--step : Stop after the next completed query; never start cleanup}';

    protected $description = 'Prepare a synthetic File Search probe offline; real API calls require separate explicit authorization';

    public function handle(FileSearchProbe $probe): int
    {
        try {
            $result = $probe->execute(
                $this->option('run') ?: null,
                (bool) $this->option('real'),
                (string) ($this->option('authorize') ?? ''),
                (bool) $this->option('cleanup'),
                $this->option('model') ?: null,
                $this->option('profile') ?: null,
                $this->option('abandon'),
                $this->option('actor') ?: null,
                $this->option('reason') ?: null,
                $this->option('cancel-query'),
                $this->option('confirm-cancel') ?: null,
                $this->option('accept-failure'),
                $this->option('confirm-failure'),
                (bool) $this->option('step'),
                $this->option('close-partial'),
            );
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
        $this->line('Probe: '.$result['id']);
        $this->line('State: '.$result['state']);
        $this->line('Mode: '.$result['mode']);
        $this->line('Profile: '.($result['profile'] ?? 'full'));
        $this->line('Execution: '.($result['execution_mode'] ?? 'foreground (legacy)'));
        $this->line('Requests: '.$result['requests'].'; generations: '.$result['generations']);
        $this->line('Private manifest: storage/app/private/gemini-probes/<UUID>/manifest.json');
        if (isset($result['summary'])) {
            $this->line('Answers matching: '.$result['summary']['answers_matching'].'/'.$result['summary']['queries']);
            $this->warn('Technical comparison only; review source evidence manually.');
        }
        if ($result['mode'] === 'simulation') {
            $this->warn('OFFLINE: no model availability, indexing or retrieval capability has been verified.');
        }

        return in_array($result['state'], ['prepared', 'cleaned', 'abandoned_unverified', 'abandoned_cleaned',
            'failure_accepted', 'query_completed', 'completed_not_scientifically_verified', 'completed_with_technical_failures', 'partially_closed'], true) ? self::SUCCESS : self::FAILURE;
    }
}
