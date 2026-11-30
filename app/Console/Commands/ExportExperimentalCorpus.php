<?php

namespace App\Console\Commands;

use App\Models\AnalysisRun;
use App\Models\RunScientificProcessing;
use App\Models\RunStage;
use App\Models\User;
use App\Services\Analysis\ScientificReceipt;
use App\Services\Analysis\ScientificResults;
use App\Services\Documents\DocumentFiles;
use App\Services\FileSearch\FileSearchTrial;
use App\Services\Operations\ExperimentalCorpusFiles as Files;
use App\Services\Operations\SupervisedTrialPacket as Packet;
use App\Services\Products\ScientificProducts;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/** Copies verified persisted artifacts only. Never generates results or performs transport. */
final class ExportExperimentalCorpus extends Command
{
    protected $signature = 'scientific:export-corpus {run} {--owner=} {--ingestion=} {--out=} {--release-sha=} {--allow-partial} {--fixture}';

    protected $description = 'Export private evaluator materials separately from administrative evidence';

    public function handle(): int
    {
        $previous = umask(0077);
        try {
            Files::guard();
            $owner = User::findOrFail((int) $this->option('owner'));
            $run = AnalysisRun::findOrFail((int) $this->argument('run'));
            Gate::forUser($owner)->authorize('view', $run);
            $fixture = (bool) $this->option('fixture');
            if ($fixture && ! app()->environment('testing')) {
                throw new RuntimeException('fixture_requires_testing');
            }
            $release = (string) $this->option('release-sha');
            if (! preg_match('/\A[0-9a-f]{40}\z/', $release)
                || (! app()->environment('testing') && basename((string) realpath(base_path())) !== $release)) {
                throw new RuntimeException('release_sha_required');
            }
            $ingestionPath = (string) $this->option('ingestion');
            Files::directory(dirname($ingestionPath));
            $ingestion = Packet::read($ingestionPath);
            $rows = $run->runDocuments()->orderBy('position')->get();
            if (($ingestion['format'] ?? null) !== 'corpus-ingestion-v1' || ($ingestion['state'] ?? null) !== 'complete'
                || ($ingestion['owner_id'] ?? null) !== $owner->id || ($ingestion['project_id'] ?? null) !== $run->project_id
                || count($ingestion['documents'] ?? []) !== $rows->count() || $rows->count() !== 7) {
                throw new RuntimeException('corpus_identity');
            }
            foreach ($rows as $i => $row) {
                $d = $ingestion['documents'][$i];
                if ($d['position'] !== $row->position || $d['document_id'] !== $row->document_id
                    || $d['sha256'] !== $row->sha256_snapshot || $d['bytes'] !== $row->size_snapshot
                    || $d['bibliographic_metadata'] !== $row->bibliographic_metadata_snapshot) {
                    throw new RuntimeException('corpus_snapshot_changed');
                }
            }
            $products = app(ScientificProducts::class);
            $json = $products->read($owner, $run, 'reports.json');
            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            if (($data['simulation_only'] ?? null) !== $fixture
                || ($data['transport'] ?? null) !== ($fixture ? 'http_fake' : 'live')
                || ($data['provenance'] ?? null) !== ($fixture ? 'provider_contract_http_fake' : 'gemini_live')) {
                throw new RuntimeException('authentic_results_required');
            }
            $processing = RunScientificProcessing::findOrFail($run->id);
            if (! $fixture && ! preg_match('/\A[0-9a-f]{64}\z/', $processing->snapshot['authorization_ref'] ?? '')) {
                throw new RuntimeException('signed_run_required');
            }
            $complete = $data['availability'] === 'technically_complete';
            if (! $complete && ! $this->option('allow-partial')) {
                throw new RuntimeException('incomplete_results_require_explicit_option');
            }
            $out = Files::output((string) $this->option('out'));
            // Exclusive claim prevents concurrent exporters and reuse after an uncertain local failure.
            Packet::exclusive($out.'.lock', Packet::json(['run_id' => $run->id]));
            $pending = $out.'.pending-'.Str::uuid();
            if (! mkdir($pending, 0700) || ! mkdir($pending.'/evaluators', 0700) || ! mkdir($pending.'/custody', 0700)) {
                throw new RuntimeException('export_directory');
            }
            $hashes = [];
            $write = static function (string $name, string $bytes) use ($pending, &$hashes): void {
                $parent = dirname($pending.'/'.$name);
                if (! is_dir($parent) && ! mkdir($parent, 0700, true)) {
                    throw new RuntimeException('export_directory');
                }
                Packet::exclusive($pending.'/'.$name, $bytes);
                $hashes[$name] = ['bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes)];
            };
            $write('evaluators/reports.json', $json);
            $write('evaluators/reports.html', $products->read($owner, $run, 'reports.html'));
            if ($data['docx_available']) {
                $write('evaluators/state-of-the-art.docx', $products->read($owner, $run, 'state-of-the-art.docx'));
            }
            $catalogue = [];
            foreach ($rows as $i => $row) {
                $document = $row->document;
                Gate::forUser($owner)->authorize('download', $document);
                if ($document->project_id !== $run->project_id || $document->sha256 !== $row->sha256_snapshot || $document->size !== $row->size_snapshot) {
                    throw new RuntimeException('original_changed');
                }
                $stream = app(DocumentFiles::class)->verifiedStream($document);
                try {
                    $bytes = stream_get_contents($stream);
                    if ($bytes === false || strlen($bytes) !== $row->size_snapshot
                        || ! hash_equals($row->sha256_snapshot, hash('sha256', $bytes))) {
                        throw new RuntimeException('original_unreadable');
                    }
                    $write('evaluators/originals/D'.($i + 1).'.pdf', $bytes);
                } finally {
                    fclose($stream);
                }
                $catalogue[] = ['label' => 'D'.($i + 1), 'document_id' => $row->document_id, 'run_document_id' => $row->id,
                    'sha256' => $row->sha256_snapshot, 'bytes' => $row->size_snapshot,
                    'original_name' => $row->original_name_snapshot, 'bibliographic_metadata' => $row->bibliographic_metadata_snapshot,
                    'bibliography_verified' => false];
                $stage = RunStage::where('run_id', $run->id)->where('run_document_id', $row->id)->where('stage', 'P1')->first();
                if ($stage?->state === 'completed') {
                    $write('evaluators/articles/D'.($i + 1).'.json', Packet::json(app(ScientificResults::class)->get($owner, $run, 'P1', $row->id)));
                }
            }
            $write('evaluators/catalogue.json', Packet::json($catalogue));
            $cuts = [];
            foreach (['A', 'B'] as $cut) {
                $path = 'private/file-search-trials/'.$run->id.'/cut-'.$cut.'.json';
                if (Storage::disk('local')->exists($path)) {
                    $bytes = Storage::disk('local')->get($path);
                    $value = json_decode($bytes, true, 64, JSON_THROW_ON_ERROR);
                    if (($value['evidence']['cut'] ?? null) !== $cut || $value['sha256'] !== FileSearchTrial::fingerprint($value['evidence'])
                        || $value['evidence']['manifest']['input_fingerprint'] !== $run->input_fingerprint
                        || $value['evidence']['manifest']['run_id'] !== $run->id
                        || $value['evidence']['authorization_sha256'] !== $processing->snapshot['authorization_ref']) {
                        throw new RuntimeException('cut_identity');
                    }
                    $cuts[$cut] = $value;
                    $write('custody/cut-'.$cut.'.json', $bytes);
                }
            }
            if (isset($cuts['B']) && (! isset($cuts['A']) || $cuts['B']['evidence']['previous_sha256'] !== $cuts['A']['sha256'])) {
                throw new RuntimeException('cut_chain');
            }
            $closed = $run->fileSearch?->cleanup_status->value === 'completed';
            if ($closed && ($run->fileSearch->cleaned_at === null || ! isset($cuts['A'], $cuts['B']) || ($cuts['B']['evidence']['phase'] ?? null) !== 'revoked'
                || ($cuts['B']['evidence']['cleanup']['phase'] ?? null) !== 'completed'
                || ($cuts['B']['evidence']['empty_inventory']['documents'] ?? null) !== [])) {
                throw new RuntimeException('closure_not_verified');
            }
            foreach (RunStage::where('run_id', $run->id)->get() as $stage) {
                if (app(ScientificReceipt::class)->read($processing, $stage) !== null) {
                    $path = 'private/scientific-receipts/'.$run->id.'/'.$processing->fingerprint.'/'.$stage->id.'.enc';
                    $write('custody/receipts/'.$stage->id.'.enc', Storage::disk('local')->get($path));
                }
            }
            $identity = ['corpus_id' => $ingestion['corpus_id'], 'ingestion_sha256' => hash('sha256', Packet::json($ingestion)),
                'owner_id' => $owner->id, 'project_id' => $run->project_id, 'run_id' => $run->id,
                'input_fingerprint' => $run->input_fingerprint, 'release_sha' => $release,
                'simulation_only' => $fixture, 'provenance' => $data['provenance'], 'availability' => $data['availability'],
                'scientifically_approved' => false, 'closure_verified' => $closed, 'documents' => $catalogue];
            $write('evaluators/corpus.json', Packet::json($identity));
            $sums = '';
            foreach ($hashes as $name => $file) {
                if (str_starts_with($name, 'evaluators/')) {
                    $sums .= $file['sha256'].'  '.substr($name, strlen('evaluators/'))."\n";
                }
            }
            $write('evaluators/SHA256SUMS', $sums);
            $write('custody/ingestion.json', Packet::json($ingestion));
            $write('custody/state.json', Packet::json(['run_status' => $run->fresh()->status->value,
                'processing_status' => $processing->fresh()->status, 'generation' => $processing->fresh()->generation,
                'requests_reserved' => $processing->fresh()->requests_reserved, 'authorization_sha256' => $processing->snapshot['authorization_ref'] ?? null,
                'stages' => RunStage::where('run_id', $run->id)->orderBy('position')->get()->map->only(['id', 'stage', 'run_document_id', 'state', 'error_code'])->all()]));
            Packet::exclusive($pending.'/index.json', Packet::json(['corpus' => $identity, 'files' => $hashes]));
            // Recheck persisted product source; never publish a mixed-generation export.
            if ($products->read($owner, $run, 'reports.json') !== $json || file_exists($out)
                || ! rename($pending, $out)) {
                throw new RuntimeException('export_publication');
            }
            $this->line(Packet::json(['run_id' => $run->id, 'availability' => $data['availability'],
                'simulation_only' => $fixture, 'closure_verified' => $closed, 'exported_files' => count($hashes)]));

            return self::SUCCESS;
        } catch (Throwable $error) {
            $reason = $error instanceof RuntimeException && preg_match('/\A[a-z_]+\z/', $error->getMessage()) ? $error->getMessage() : 'verification_failed';
            $this->error('corpus_export_blocked:'.$reason.'; retain pending files for review');

            return self::FAILURE;
        } finally {
            umask($previous);
        }
    }
}
