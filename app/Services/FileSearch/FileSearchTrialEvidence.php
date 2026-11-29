<?php

namespace App\Services\FileSearch;

use App\Models\RunFileSearch;
use App\Models\RunScientificProcessing;
use App\Models\RunStage;
use App\Support\PrivateRuntimeDirectory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** Two private, exclusive-create cuts, projected only from canonical evidence. */
final class FileSearchTrialEvidence
{
    public function capture(int $runId, string $cut): string
    {
        if (DB::transactionLevel() !== 0 || ! in_array($cut, ['A', 'B'], true)) {
            throw new FileSearchCoordinationException('trial_evidence_context');
        }
        $trial = app(FileSearchTrial::class);
        if ($cut === 'A' && $trial->integrated() && Storage::disk('local')->exists($this->path($runId, 'A'))) {
            $this->assertCutA($runId);

            return $this->path($runId, 'A');
        }
        if ($cut === 'A') {
            $trial->inspect($runId);
        }
        $permission = $trial->evidence($runId);
        $evidence = DB::transaction(function () use ($runId, $cut, $permission): array {
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            $p = RunFileSearch::query()->findOrFail($runId);
            if ($p->ready_at === null || $p->remote_store_name === null || $p->documents()->count() !== count($permission['manifest']['documents'])) {
                throw new FileSearchCoordinationException('trial_evidence_incomplete');
            }
            $checkpoint = $p->getAttribute('verification_checkpoint');
            $previous = null;
            if ($cut === 'A') {
                if ($p->preparation_status->value !== 'ready' || $p->cleanup_status->value !== 'not_requested'
                    || $p->documents()->where('status', 'active')->where('provider_state', 'STATE_ACTIVE')->count() !== count($permission['manifest']['documents'])) {
                    throw new FileSearchCoordinationException('trial_evidence_incomplete');
                }
                VerificationCheckpoint::assertEvidence($p, complete: true);
            } else {
                $a = json_decode(Storage::disk('local')->get($this->path($runId, 'A')), true, 32, JSON_THROW_ON_ERROR);
                $previous = $a['sha256'];
                if (! hash_equals($previous, FileSearchTrial::fingerprint($a['evidence']))
                    || $a['evidence']['authorization_sha256'] !== $permission['authorization_sha256']
                    || $a['evidence']['manifest'] !== $permission['manifest'] || $a['evidence']['store'] !== $p->remote_store_name
                    || array_intersect_key($permission['used'], $a['evidence']['used']) !== $a['evidence']['used']
                    || $p->cleanup_status->value !== 'completed' || $p->cleaned_at === null || $permission['phase'] !== 'revoked'
                    || $p->documents()->where('status', 'deleted')->whereNotNull('deleted_at')->count() !== count($permission['manifest']['documents'])) {
                    throw new FileSearchCoordinationException('trial_evidence_incomplete');
                }
                $cleanup = CleanupCheckpoint::validate($checkpoint['cleanup'] ?? null);
                $last = $p->operations()->whereKey($cleanup['last_intent_id'])->firstOrFail();
                if ($cleanup['phase'] !== 'completed' || $cleanup['page_count'] < 1 || $cleanup['next_page_token'] !== null
                    || $cleanup['unexpected_document_names'] !== []
                    || $last->kind->value !== 'get_store' || $last->getAttribute('remote_resource_name') !== $p->remote_store_name
                    || ! $last->observations()->where('state', 'confirmed')
                        ->where('http_status', 404)->where('request_fingerprint', CleanupCheckpoint::fingerprint($p, $cleanup))->exists()) {
                    throw new FileSearchCoordinationException('trial_evidence_cleanup_checkpoint');
                }
                foreach ($a['evidence']['journal'] as $event) {
                    $current = array_map(fn ($v) => $v instanceof \BackedEnum ? $v->value : $v, $p->operations()->whereKey($event['id'])->firstOrFail()->only(array_keys($event)));
                    if ($current !== $event) {
                        throw new FileSearchCoordinationException('trial_evidence_history_changed');
                    }
                }
                $deleteStore = $p->operations()->whereNull('intent_id')->where('kind', 'delete_store')->sole();
                if (! $deleteStore->observations()->where('state', 'confirmed')->where('error_code', 'cleanup_absence_confirmed')->where('http_status', 404)->exists()) {
                    throw new FileSearchCoordinationException('trial_evidence_store_absence');
                }
                $empty = $p->operations()->where('kind', 'list_documents')->where('state', 'confirmed')
                    ->where('id', '<', $deleteStore->id)->whereNotNull('request_fingerprint')
                    ->where('id', '>', $a['evidence']['journal'][array_key_last($a['evidence']['journal'])]['id'])->latest('id')->first();
                // Reconstruct the exact canonical checkpoint immediately before DELETE store.
                // Bindings omit mutable deletion status, so its fingerprint remains verifiable.
                $emptyCheckpoint = array_replace($cleanup, ['phase' => 'store_delete', 'last_intent_id' => $empty?->intent_id]);
                if ($empty === null || $empty->getAttribute('request_fingerprint') !== CleanupCheckpoint::fingerprint($p, $emptyCheckpoint)) {
                    throw new FileSearchCoordinationException('trial_evidence_empty_inventory');
                }
                foreach ($a['evidence']['bindings'] as $binding) {
                    $document = $p->documents()->whereKey($binding['run_document_id'])->firstOrFail();
                    foreach (['remote_store_name', 'remote_document_name', 'remote_operation_name'] as $key) {
                        if ($document->getAttribute($key) !== $binding[$key]) {
                            throw new FileSearchCoordinationException('trial_evidence_associations_changed');
                        }
                    }
                }
                foreach ($p->documents as $document) {
                    if (! $p->operations()->where('kind', 'get_document')->where('state', 'confirmed')
                        ->where('remote_resource_name', $document->getAttribute('remote_document_name'))
                        ->where('http_status', 404)->exists()
                        || ! $p->operations()->where('kind', 'delete_document')->where('state', 'confirmed')
                            ->where('remote_resource_name', $document->getAttribute('remote_document_name'))
                            ->where('error_code', 'cleanup_absence_confirmed')->where('http_status', 404)->exists()) {
                        throw new FileSearchCoordinationException('trial_evidence_document_absence');
                    }
                }
            }
            // Explicit allowlist: no cursor, session URL, response body, token or credential.
            $evidence = ['version' => 1, 'cut' => $cut, 'previous_sha256' => $previous,
                ...$permission, 'store' => $p->remote_store_name, 'ready_at' => $p->getAttribute('ready_at')->toISOString(),
                'preparation_status' => $p->preparation_status->value, 'cleanup_status' => $p->cleanup_status->value,
                'cleaned_at' => $p->getAttribute('cleaned_at')?->toISOString(),
                'inventory' => array_intersect_key($checkpoint, array_flip(['phase', 'seen_run_document_ids', 'page_count', 'last_checked_at'])),
                'bindings' => $p->documents()->orderBy('run_document_id')->get()->map->only([
                    'run_document_id', 'remote_store_name', 'remote_document_name', 'remote_operation_name', 'status', 'provider_state',
                ])->all(),
                'journal' => $p->operations()->orderBy('id')->get()->map->only([
                    'id', 'intent_id', 'run_document_id', 'kind', 'state', 'remote_resource_name', 'request_fingerprint', 'error_code', 'http_status',
                ])->map(fn ($row) => array_map(fn ($v) => $v instanceof \BackedEnum ? $v->value : $v, $row))->all()];
            if ($cut === 'B') {
                $scientific = RunScientificProcessing::query()->find($runId);
                if ($scientific !== null) {
                    $evidence['scientific'] = ['status' => $scientific->status, 'admission_sha256' => $scientific->fingerprint,
                        'requests_reserved' => $scientific->requests_reserved, 'scientifically_approved' => false,
                        'units' => RunStage::query()->where('run_id', $runId)->orderBy('position')->get()
                            ->map->only(['id', 'stage', 'state', 'request_sha256', 'response_sha256', 'result_sha256', 'error_code'])->all()];
                }
                $evidence['cleanup'] = array_intersect_key($cleanup, array_flip(['phase', 'page_count', 'last_intent_id']));
                $evidence['empty_inventory'] = ['documents' => [], 'observation_id' => $empty->id,
                    'checkpoint_sha256' => $empty->getAttribute('request_fingerprint'),
                    'before_delete_store_intent_id' => $deleteStore->id];
            }

            return $evidence;
        });
        $bytes = json_encode(['sha256' => FileSearchTrial::fingerprint($evidence), 'evidence' => $evidence], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
        $path = $this->path($runId, $cut);
        $disk = Storage::disk('local');
        PrivateRuntimeDirectory::ensure($disk, dirname($path));
        if ($disk->exists($path)) {
            if ($disk->get($path) !== $bytes) {
                throw new FileSearchCoordinationException('trial_evidence_exists');
            }

            return $path;
        }
        $handle = @fopen($disk->path($path), 'x+b');
        if ($handle === false) {
            throw new FileSearchCoordinationException('trial_evidence_storage');
        }
        try {
            if (fwrite($handle, $bytes) !== strlen($bytes) || ! fflush($handle) || ! fsync($handle)) {
                throw new FileSearchCoordinationException('trial_evidence_storage');
            }
        } finally {
            fclose($handle);
        }

        return $path;
    }

    /** Recheck the exclusive cut against the signed identity and canonical resources, not visible names. */
    public function assertCutA(int $runId): void
    {
        try {
            $trial = app(FileSearchTrial::class);
            $permission = $trial->evidence($runId);
            $cut = json_decode(Storage::disk('local')->get($this->path($runId, 'A')), true, 32, JSON_THROW_ON_ERROR);
            $p = RunFileSearch::query()->findOrFail($runId);
            if (! hash_equals($cut['sha256'], FileSearchTrial::fingerprint($cut['evidence']))
                || $cut['evidence']['cut'] !== 'A' || $cut['evidence']['manifest'] !== $permission['manifest']
                || $cut['evidence']['authorization_sha256'] !== $permission['authorization_sha256']
                || $cut['evidence']['store'] !== $p->remote_store_name
                || array_intersect_key($permission['used'], $cut['evidence']['used']) !== $cut['evidence']['used']) {
                throw new FileSearchCoordinationException('trial_cut_a_invalid');
            }
            foreach ($cut['evidence']['bindings'] as $binding) {
                $document = $p->documents()->whereKey($binding['run_document_id'])->firstOrFail();
                foreach (['remote_store_name', 'remote_document_name', 'remote_operation_name'] as $key) {
                    if ($document->getAttribute($key) !== $binding[$key]) {
                        throw new FileSearchCoordinationException('trial_cut_a_invalid');
                    }
                }
            }
            if (count($cut['evidence']['bindings']) !== $p->documents()->count()) {
                throw new FileSearchCoordinationException('trial_cut_a_invalid');
            }
        } catch (\Throwable) {
            throw new FileSearchCoordinationException('trial_cut_a_invalid');
        }
    }

    private function path(int $runId, string $cut): string
    {
        return 'private/file-search-trials/'.$runId.'/cut-'.$cut.'.json';
    }
}
