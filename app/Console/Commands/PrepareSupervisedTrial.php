<?php

namespace App\Console\Commands;

use App\Models\AnalysisRun;
use App\Models\Project;
use App\Models\RunFileSearch;
use App\Models\RunStage;
use App\Services\Analysis\AnalysisConfiguration;
use App\Services\Analysis\ScientificProfile;
use App\Services\FileSearch\OperationalPolicy;
use App\Services\FileSearch\RunOneAdministrativeClosure;
use App\Services\Operations\SupervisedTrialPacket as Packet;
use DateTimeImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

/** Local canonical inputs only: no admission, permit, queue dispatch or transport. */
final class PrepareSupervisedTrial extends Command
{
    protected $signature = 'file-search:trial-packet {project} {--owner=} {--document=*} {--key=} {--plan=} {--out=} {--release-sha=} {--fixture}';

    protected $description = 'Create normal trial inputs and export a private unsigned approval packet';

    public function handle(): int
    {
        try {
            // Block accidental HTTP throughout the preparation process, including providers/hooks.
            Http::preventStrayRequests();
            $fixture = (bool) $this->option('fixture');
            if ($fixture && ! app()->environment('testing')) {
                throw new \RuntimeException('fixture_requires_testing');
            }
            $out = (string) $this->option('out');
            $parent = realpath(dirname($out));
            $private = realpath(storage_path('app/private'));
            if ($out === '' || $parent === false || $private === false
                || ! str_starts_with(str_replace('\\', '/', $parent).'/', str_replace('\\', '/', $private).'/')
                || file_exists($out) || is_link($out)) {
                throw new \RuntimeException('new_private_output_required');
            }
            $plan = Packet::read((string) $this->option('plan'));
            if (array_keys($plan) !== ['operator', 'provider_project_key', 'policy', 'budgets', 'windows', 'local_input']) {
                throw new \RuntimeException('plan_shape');
            }
            // Reject incomplete templates before creating the time-bound run.
            OperationalPolicy::configured($plan['provider_project_key'], $plan['policy']);
            if (preg_match('/\A[0-9a-f]{40}\z/', (string) $this->option('release-sha')) !== 1
                || ! is_array($plan['windows']) || array_keys($plan['windows']) !== ['preparation', 'science', 'cleanup']) {
                throw new \RuntimeException('plan_or_release');
            }
            foreach ($plan['windows'] as $seconds) {
                if (! is_int($seconds) || $seconds < 1 || $seconds > 15000) {
                    throw new \RuntimeException('plan_window');
                }
            }
            // A stale/uncertain earlier preparation must not be hidden by creating another run.
            if (RunFileSearch::query()->where('cleanup_status', '!=', 'completed')->get()
                ->contains(fn ($p) => ! app(RunOneAdministrativeClosure::class)->verified($p))
                || RunStage::query()->where('state', 'uncertain')->exists()) {
                throw new \RuntimeException('previous_trial_not_closed');
            }
            $exit = $this->call('file-search:trial-input', ['project' => $this->argument('project'),
                '--owner' => $this->option('owner'), '--document' => $this->option('document'), '--key' => $this->option('key')]);
            if ($exit !== self::SUCCESS) {
                return self::FAILURE;
            }
            $run = AnalysisRun::query()->where('project_id', (int) $this->argument('project'))
                ->where('idempotency_key', strtolower((string) $this->option('key')))->firstOrFail();
            $issued = new DateTimeImmutable(DB::selectOne('select clock_timestamp() as instant')->instant);
            $configuration = AnalysisConfiguration::validate($run->configuration_snapshot);
            $rows = $run->runDocuments()->orderBy('position')->get();
            $input = ['fingerprint_version' => 1, 'project_id' => $run->project_id, 'topic' => $run->topic_snapshot,
                'configuration' => $configuration, 'documents' => $rows->map(fn ($d) => $d->only([
                    'project_id', 'document_id', 'sha256_snapshot', 'original_name_snapshot', 'size_snapshot', 'mime_snapshot', 'position']))->all()];
            $manifest = ['simulation_only' => false, 'run_id' => $run->id, 'project_id' => $run->project_id,
                'owner_id' => Project::query()->findOrFail($run->project_id)->user_id, 'operator' => $plan['operator'],
                'provider_project_key' => $plan['provider_project_key'], 'input_fingerprint' => $run->input_fingerprint,
                'profile' => $configuration['indexing_profile'], 'policy' => $plan['policy'],
                'documents' => $rows->map(fn ($d) => $d->only(['id', 'document_id', 'position', 'size_snapshot', 'sha256_snapshot']))->all(),
                'issued_at' => $issued->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z'),
                'expires_at' => $issued->modify('+'.array_sum($plan['windows']).' seconds')->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z'),
                'version' => 2, 'scientific_profile' => ScientificProfile::providerSnapshot($rows->count(), $fixture ? 'http_fake' : 'live'),
                'budgets' => $plan['budgets'], 'windows' => $plan['windows'], 'operations' => ['prepare', 'F2.4', 'P1', 'P2', 'P3', 'P4', 'P5', 'P6', 'cleanup'],
                'local_input' => $plan['local_input']];
            $packet = ['format' => 'supervised-trial-packet-v1', 'release_sha' => $this->option('release-sha'),
                'created_at' => $run->created_at->utc()->format('Y-m-d\TH:i:s.u\Z'), 'input' => $input, 'manifest' => $manifest];
            $summary = Packet::validate($packet, $issued, $fixture);
            Packet::exclusive($out, Packet::json($packet));
            $this->line(Packet::json([...$summary, 'packet_sha256' => hash('sha256', Packet::json($packet)), 'signed' => false]));

            return self::SUCCESS;
        } catch (Throwable $error) {
            // Never print source rows, file contents, exception traces or environment.
            $reason = $error instanceof \RuntimeException && preg_match('/\A[a-z_]+\z/', $error->getMessage()) ? $error->getMessage() : 'invalid_input';
            $this->error('trial_packet_blocked:'.$reason.'; retain the existing idempotency key');

            return self::FAILURE;
        }
    }
}
