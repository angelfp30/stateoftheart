<?php

namespace App\Console\Commands;

use App\Models\AnalysisRun;
use App\Models\RunScientificProcessing;
use App\Models\RunStage;
use App\Services\FileSearch\FileSearchTrial;
use App\Services\Operations\SupervisedTrialPacket as Packet;
use App\Services\Products\ScientificProducts;
use DateTimeImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/** Reports canonical state; never dispatches, recovers, advances or grants a permit. */
final class ObserveSupervisedTrial extends Command
{
    protected $signature = 'file-search:trial-observe {packet} {--sha256=} {--authorization-hash=} {--verify-products}';

    protected $description = 'Inspect one supervised run without advancing its coordinators';

    public function handle(): int
    {
        try {
            $packet = Packet::read((string) $this->argument('packet'));
            if (! hash_equals(hash('sha256', Packet::json($packet)), (string) $this->option('sha256'))) {
                throw new \RuntimeException('packet_hash');
            }
            $fixture = $packet['manifest']['scientific_profile']['transport'] === 'http_fake';
            if ($fixture && ! app()->environment('testing')) {
                throw new \RuntimeException('fixture_requires_testing');
            }
            $clock = DB::selectOne("select clock_timestamp() as instant, current_setting('client_connection_check_interval') as postgres_check");
            $now = new DateTimeImmutable($clock->instant);
            $summary = Packet::validate($packet, $now, $fixture, true);
            $m = $packet['manifest'];
            $run = AnalysisRun::query()->with('project', 'fileSearch')->whereKey($m['run_id'])->firstOrFail();
            if ($run->project->user_id !== $m['owner_id'] || $run->project_id !== $m['project_id']
                || $run->input_fingerprint !== $m['input_fingerprint']
                || $run->runDocuments()->orderBy('position')->get()->map(fn ($d) => $d->only(['id', 'document_id', 'position', 'size_snapshot', 'sha256_snapshot']))->all() !== $m['documents']) {
                throw new \RuntimeException('canonical_identity');
            }
            $p = $run->fileSearch;
            $science = RunScientificProcessing::query()->find($run->id);
            $uncertain = RunStage::query()->where('run_id', $run->id)->where('state', 'uncertain')->count();
            $checkpoint = 'prepared';
            $reason = null;
            $authorization = (string) $this->option('authorization-hash');
            $cuts = [];
            foreach (['A', 'B'] as $cut) {
                $path = 'private/file-search-trials/'.$run->id.'/cut-'.$cut.'.json';
                if (Storage::disk('local')->exists($path)) {
                    $value = json_decode(Storage::disk('local')->get($path), true, 64, JSON_THROW_ON_ERROR);
                    if (! hash_equals(FileSearchTrial::fingerprint($value['evidence']), $value['sha256'])
                        || $value['evidence']['manifest'] !== $m || $authorization === ''
                        || $value['evidence']['authorization_sha256'] !== $authorization) {
                        throw new \RuntimeException('cut_identity');
                    }
                    $cuts[$cut] = $value;
                }
            }
            if ($p !== null) {
                $checkpoint = $p->cleanup_status->value === 'not_requested' ? 'documental' : 'cleanup';
                if ($p->preparation_status->value === 'ready' && $p->cleanup_status->value === 'not_requested') {
                    $checkpoint = 'ready_for_science';
                    if (! isset($cuts['A'])) {
                        throw new \RuntimeException('cut_A_missing');
                    }
                }
                if ($science !== null && $p->cleanup_status->value === 'not_requested') {
                    if ($authorization === '' || ($science->snapshot['authorization_ref'] ?? null) !== $authorization) {
                        throw new \RuntimeException('science_authorization');
                    }
                    if ($science->status === 'completed') {
                        $checkpoint = 'ready_for_products';
                    } elseif ($science->status === 'active') {
                        $checkpoint = 'science';
                    }
                }
                if ($p->cleanup_status->value === 'completed') {
                    if (! isset($cuts['A'], $cuts['B']) || $p->cleaned_at === null
                        || $cuts['B']['evidence']['previous_sha256'] !== $cuts['A']['sha256']
                        || $cuts['B']['evidence']['phase'] !== 'revoked'
                        || ($cuts['B']['evidence']['cleanup']['phase'] ?? null) !== 'completed'
                        || ($cuts['B']['evidence']['empty_inventory']['documents'] ?? null) !== []) {
                        throw new \RuntimeException('closure_not_verified');
                    }
                    $checkpoint = 'closed';
                }
                if ($p->cleanup_status->value === 'needs_review' || ($p->cleanup_status->value === 'not_requested'
                    && in_array($p->preparation_status->value, ['needs_review', 'failed', 'cancelled', 'paused'], true))
                    || $p->providerControl?->getAttribute('pause_code') !== null) {
                    $reason = 'operational_review';
                }
            }
            if ($uncertain > 0 || ($science !== null && $science->requests_reserved > $m['budgets']['science'])) {
                $reason = 'uncertain_or_budget';
            }
            if ($science !== null && in_array($science->status, ['interrupted', 'failed', 'cancelled', 'revoked', 'awaiting_p5_p6'], true)) {
                $reason = 'scientific_review';
            }
            if ($now >= new DateTimeImmutable($m['expires_at']) && $checkpoint !== 'closed') {
                $reason = 'expired';
            }
            if ($this->option('verify-products')) {
                foreach (['reports.json', 'reports.html', 'state-of-the-art.docx'] as $name) {
                    app(ScientificProducts::class)->read($run->project->user, $run, $name);
                }
            }
            $due = $p?->getAttribute('next_action_at');
            if ($checkpoint === 'science') {
                $due = $science->next_action_at;
            }
            $this->line(Packet::json(['run' => $run->id, 'checkpoint' => $reason === null ? $checkpoint : 'halt',
                'reason' => $reason, 'preparation' => $p?->preparation_status->value, 'cleanup' => $p?->cleanup_status->value,
                'science' => $science?->status, 'requests_reserved' => $science?->requests_reserved,
                'uncertain' => $uncertain, 'wait_seconds' => $due === null ? 1 : max(1, min(20, $due->getTimestamp() - $now->getTimestamp())),
                'cut_A' => $cuts['A']['sha256'] ?? null, 'cut_B' => $cuts['B']['sha256'] ?? null,
                'expires_at' => $summary['expires_at'], 'products_verified' => (bool) $this->option('verify-products'),
                'postgres_check' => $clock->postgres_check, 'os_termination_verified' => false]));

            return $reason === null ? self::SUCCESS : self::FAILURE;
        } catch (Throwable) {
            $this->line(Packet::json(['checkpoint' => 'halt', 'reason' => 'observation_unavailable']));

            return self::FAILURE;
        }
    }
}
