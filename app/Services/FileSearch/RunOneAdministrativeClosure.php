<?php

namespace App\Services\FileSearch;

use App\Enums\AnalysisRunStatus;
use App\Models\AnalysisRun;
use App\Models\FileSearchOperation;
use App\Models\Project;
use App\Models\RunFileSearch;
use App\Models\RunScientificProcessing;
use App\Services\Analysis\ScientificProcessing;
use App\Services\Operations\SupervisedTrialPacket;
use App\Services\Operations\SystemdWorkerBoundary;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/** Three explicitly approved incidents only. No HTTP, renewed permission, synthetic confirmation or counter refund. */
final class RunOneAdministrativeClosure
{
    public const CLOSED = 'administratively_closed_run_1';

    use ClosesRunThreeIncident;

    public const CLOSED_TWO = 'administratively_closed_run_2';

    public const CLOSED_THREE = 'administratively_closed_run_3';

    private const INCIDENTS = [
        1 => ['first' => 1, 'last' => 9, 'closed' => self::CLOSED],
        2 => ['first' => 34, 'last' => 42, 'closed' => self::CLOSED_TWO],
        3 => ['first' => 0, 'last' => PHP_INT_MAX, 'closed' => self::CLOSED_THREE],
    ];

    public function __construct(private readonly ?string $testingDirectory = null)
    {
        if ($testingDirectory !== null && ! app()->environment('testing')) {
            throw new RuntimeException('administrative_test_path_forbidden');
        }
    }

    /** Safe metadata for preparing the separately approved root-owned closure receipt. */
    /** @return array<string,mixed> */
    public function inspect(int $runId = 1): array
    {
        $this->incident($runId);
        $p = RunFileSearch::query()->findOrFail($runId);
        if ($runId === 3) {
            return [...RunThreeClosureEvidence::inspect($p), 'administratively_closed' => $p->error_code === self::CLOSED_THREE, 'archive_verified' => $this->verified($p)];
        }

        return ['run' => $runId, 'provider_project_key' => $p->getAttribute('provider_project_key'),
            'store' => $p->remote_store_name, 'operations_sha256' => $this->history($runId),
            'operation_rows' => $p->operations()->count(), 'preparation' => $p->preparation_status->value,
            'run_status' => $p->run->status->value, 'cleanup_status' => $p->cleanup_status->value,
            'cleaned_at' => $p->getAttribute('cleaned_at'), 'provider_pause_code' => $p->providerControl->getAttribute('pause_code'),
            'lease_active' => $p->getAttribute('lease_token') !== null, 'provider_busy' => $p->providerControl->getAttribute('busy_token') !== null,
            'queued_jobs' => DB::table('jobs')->whereIn('queue', ['file-search-trial-'.$runId, 'scientific-trial-'.$runId])->count(),
            'science_status' => RunScientificProcessing::query()->find($runId)?->status,
            'science_requests_reserved' => RunScientificProcessing::query()->find($runId)?->requests_reserved,
            'administratively_closed' => $p->getAttribute('error_code') === $this->incident($runId)['closed'],
            'archive_verified' => $this->verified($p),
            'first_document' => $p->run->runDocuments()->orderBy('position')->firstOrFail()->only(['id', 'size_snapshot', 'mime_snapshot']),
            'display_name' => 'soa-'.$p->documents()->whereKey($p->run->runDocuments()->orderBy('position')->firstOrFail()->id)->firstOrFail()->correlation_key,
            'remote_operation_name' => $p->documents()->orderBy('run_document_id')->firstOrFail()->remote_operation_name,
            'recorded_operation_names' => $p->operations()->whereIn('kind', ['finish_upload', 'get_operation'])
                ->pluck('remote_resource_name')->push($p->documents()->orderBy('run_document_id')->firstOrFail()->remote_operation_name)
                ->filter(fn ($name) => ResourceNames::operation($name, $p->remote_store_name))->unique()->values()->all(),
            'capacity' => $this->capacitySummary($p)];
    }

    private function history(int $runId): string
    {
        $incident = $this->incident($runId);
        $rows = FileSearchOperation::query()->where('run_id', $runId)->whereBetween('id', [$incident['first'], $incident['last']])->orderBy('id')->get()
            ->map(fn ($row) => $row->getRawOriginal())->all();

        return hash('sha256', SupervisedTrialPacket::json($rows));
    }

    /** The archive must remain installed for subsequent cleanup of other runs. */
    public function verified(RunFileSearch $p): bool
    {
        if ($p->run_id === 3) {
            return $this->verifiedThree($p);
        }
        if (! isset(self::INCIDENTS[$p->run_id]) || $p->preparation_status->value !== 'cancelled'
            || $p->getAttribute('error_code') !== self::INCIDENTS[$p->run_id]['closed']) {
            return false;
        }
        try {
            $r = $this->receipt($p);
            $this->need($p->operations()->count() === 33);
            foreach ($r['steps'] as $i => $step) {
                $root = $p->operations()->whereNull('intent_id')->where('request_fingerprint', $this->importFingerprint($i, $p->run_id))->firstOrFail();
                $last = $root->observations()->latest('id')->firstOrFail();
                $this->need($last->state->value === 'confirmed' && $last->getAttribute('http_status') === $step['status']
                    && $last->getAttribute('error_code') === 'administrative_evidence_imported');
            }

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /** A human-approved administrative assertion, not a replay of the expired trial. */
    /** @return array<string,mixed> */
    private function receipt(RunFileSearch $p): array
    {
        $r = json_decode($this->read('closure.json', $p->run_id), true, 32, JSON_THROW_ON_ERROR);
        $packet = json_decode($this->read('packet.json', $p->run_id), true, 32, JSON_THROW_ON_ERROR);
        $approved = $this->read('approved.json', $p->run_id);
        $envelope = json_decode($approved, true, 32, JSON_THROW_ON_ERROR);
        $key = $this->read('authority.pub', $p->run_id);
        $pin = app()->environment('testing') ? hash('sha256', $key) : FileSearchTrialAuthorization::authoritySha256();
        SupervisedTrialPacket::verify($packet, $envelope, $key, $pin, allowExpired: true);
        $m = $envelope['manifest'];
        $this->need($p->run_id !== 2 || app()->environment('testing')
            || $packet['release_sha'] === 'ce3deb72eb1fbf6e1eb1c027044abdc293765bd6');
        $this->need(app()->environment('testing') || $envelope['purpose'] === 'file-search-live-v1');
        $this->need(($r['version'] ?? null) === 1 && ($r['run'] ?? null) === $p->run_id && $m['run_id'] === $p->run_id
            && $r['provider_project_key'] === $p->getAttribute('provider_project_key')
            && $r['provider_project_key'] === $m['provider_project_key']
            && $r['store'] === $p->remote_store_name && ResourceNames::store($r['store'])
            && ResourceNames::document($r['document'], $r['store'])
            && $m['project_id'] === $p->run->project_id && $m['owner_id'] === $p->run->project->user_id
            && $m['input_fingerprint'] === $p->run->input_fingerprint
            && $r['authorization_sha256'] === hash('sha256', $approved)
            && $r['journal_sha256'] === hash('sha256', $this->read('state.jsonl', $p->run_id))
            && $r['operations_sha256'] === $this->history($p->run_id)
            && preg_match('/\A[a-z_][a-z0-9_-]{0,31}\z/', $r['actor']) === 1);
        $documents = $p->run->runDocuments()->orderBy('position')->get();
        $this->need($documents->count() === 7 && $documents->map(fn ($d) => $d->only(['id', 'document_id', 'position', 'size_snapshot', 'sha256_snapshot']))->all() === $m['documents']);
        $first = $p->documents()->where('run_document_id', $documents->first()->id)->firstOrFail();
        $this->need($r['display_name'] === 'soa-'.$first->correlation_key
            && $r['size_bytes'] === $documents->first()->size_snapshot && $r['mime_type'] === 'application/pdf');
        $steps = [
            ['GET', $r['store'], 200], ['LIST', $r['store'], 200], ['GET', $r['document'], 200],
            ['DELETE', $r['document'], 200], ['GET', $r['document'], 404],
            ['LIST', $r['store'], 200], ['DELETE', $r['store'], 200], ['GET', $r['store'], 404],
        ];
        $this->need(count($r['steps']) === count($steps));
        $last = null;
        foreach ($steps as $i => $expected) {
            $step = $r['steps'][$i];
            $this->need([$step['method'], $step['resource'], $step['status']] === $expected);
            $time = new \DateTimeImmutable($step['at']);
            $this->need($last === null || $time >= $last);
            $this->need($time <= new \DateTimeImmutable('+5 minutes'));
            $last = $time;
            $bytes = $this->read('evidence-'.$i.'.json', $p->run_id);
            $this->need(hash('sha256', $bytes) === $step['evidence_sha256']);
            $body = json_decode($bytes, true, 32, JSON_THROW_ON_ERROR);
            if ($i === 0) {
                $this->need(($body['name'] ?? null) === $r['store']);
            } elseif ($i === 1 || $i === 5) {
                $items = $p->run_id === 2 && array_key_exists('documents', $body) ? $body['documents'] : ($body['documents'] ?? []);
                $this->need(is_array($items) && ($body['nextPageToken'] ?? '') === '' && count($items) === ($i === 1 ? 1 : 0));
                if ($i === 1) {
                    $this->remoteIdentity($items[0], $r);
                }
            } elseif ($i === 2) {
                $this->remoteIdentity($body, $r);
            } elseif ($i === 4 || $i === 7) {
                $this->need(($body['error']['code'] ?? null) === 404 && ($body['error']['status'] ?? null) === 'NOT_FOUND');
            } else {
                $this->need($body === []);
            }
        }
        $this->need($r['steps'][1]['documents'] === [$r['document']] && $r['steps'][1]['next_page_token'] === null
            && $r['steps'][5]['documents'] === [] && $r['steps'][5]['next_page_token'] === null
            && $r['steps'][6]['force'] === false);
        $rows = explode("\n", rtrim($this->read('state.jsonl', $p->run_id), "\n"));
        $lastUsed = [];
        foreach ($rows as $i => $line) {
            $state = json_decode($line, true, 32, JSON_THROW_ON_ERROR);
            $this->need($state['sequence'] === $i && $state['authorization'] === $r['authorization_sha256']
                && $state['phase'] === 'preparation' && array_diff_assoc($lastUsed, $state['used']) === []);
            $lastUsed = $state['used'];
        }
        $this->need(count($rows) === 7 && count($lastUsed) === 3 && array_unique(array_values($lastUsed)) === ['preparation']);
        $this->need(array_map('intval', array_keys($lastUsed)) === FileSearchOperation::query()->where('run_id', $p->run_id)->whereBetween('id', [$this->incident($p->run_id)['first'], $this->incident($p->run_id)['last']])->whereNull('intent_id')->orderBy('id')->pluck('id')->all());

        return $r;
    }

    private function importFingerprint(int $index, int $runId): string
    {
        return hash('sha256', 'administrative-import:'.hash('sha256', $this->read('closure.json', $runId)).':'.$index);
    }

    /** Import retrospective administrative observations, explicitly NOT original upload confirmations.
     * @param  array<string,mixed>  $receipt
     */
    private function importEvidence(RunFileSearch $p, array $receipt): void
    {
        $documentId = $p->run->runDocuments()->orderBy('position')->firstOrFail()->id;
        foreach ($receipt['steps'] as $i => $step) {
            $document = in_array($i, [2, 3, 4], true);
            $kind = match ($i) {
                0, 7 => 'get_store', 1, 5 => 'list_documents', 2, 4 => 'get_document', 3 => 'delete_document', 6 => 'delete_store',
                default => throw new RuntimeException('administrative_import_step_invalid'),
            };
            $base = ['run_id' => $p->run_id, 'run_document_id' => $document ? $documentId : null,
                'subject_key' => $document ? 'document:'.$documentId : 'store', 'kind' => $kind,
                'remote_store_name' => $receipt['store'], 'remote_resource_name' => $step['resource'],
                'request_fingerprint' => $this->importFingerprint($i, $p->run_id), 'error_code' => 'administrative_evidence_imported'];
            $root = (new FileSearchOperation)->forceFill([...$base, 'event_key' => (string) Str::uuid(), 'state' => 'prepared']);
            $root->save();
            foreach (['dispatched', 'confirmed'] as $state) {
                (new FileSearchOperation)->forceFill([...$base, 'event_key' => (string) Str::uuid(),
                    'intent_id' => $root->id, 'state' => $state, 'http_status' => $state === 'confirmed' ? $step['status'] : null])->save();
            }
        }
    }

    /** @param array<string,mixed> $body
     * @param  array<string,mixed>  $receipt
     */
    private function remoteIdentity(array $body, array $receipt): void
    {
        $this->need(($body['name'] ?? null) === $receipt['document']
            && ($body['displayName'] ?? null) === $receipt['display_name']
            && (string) ($body['sizeBytes'] ?? '') === (string) $receipt['size_bytes']
            && ($body['mimeType'] ?? null) === 'application/pdf' && ($body['state'] ?? null) === 'STATE_ACTIVE');
    }

    private function read(string $file, int $runId): string
    {
        $this->incident($runId);
        $dir = $this->testingDirectory === null ? '/etc/stateoftheart/incidents/run-'.$runId
            : ($runId === 1 ? $this->testingDirectory : $this->testingDirectory.'/run-'.$runId);
        $path = $dir.'/'.$file;
        if (! app()->environment('testing')) {
            foreach (['/etc', '/etc/stateoftheart', '/etc/stateoftheart/incidents', $dir, $path] as $part) {
                clearstatcache(true, $part);
                $s = lstat($part);
                $this->need($s !== false && $s['uid'] === 0 && ($s['mode'] & 0022) === 0
                    && ! is_link($part) && realpath($part) === $part && ! is_writable($part));
            }
            $this->need((fileperms($path) & 0007) === 0);
        }
        $this->need(is_file($path) && ! is_link($path) && filesize($path) <= 1048576);
        $bytes = file_get_contents($path);
        $this->need($bytes !== false);

        return $bytes;
    }

    public function close(string $digest, string $confirmation, int $runId = 1): void
    {
        if ($runId === 3) {
            $this->closeThree($digest, $confirmation);

            return;
        }
        $incident = $this->incident($runId);
        $this->need(preg_match('/\A[0-9a-f]{64}\z/', $digest) === 1 && $confirmation === 'CLOSE-RUN-'.$runId.':'.$digest);
        $this->need(hash_equals($digest, hash('sha256', $this->read('closure.json', $runId))));
        if (! app()->environment('testing')) {
            $this->need(PHP_SAPI === 'cli' && PHP_OS_FAMILY === 'Linux'
                && (posix_getpwuid(posix_geteuid())['name'] ?? null) === 'stateoftheart-worker');
            SystemdWorkerBoundary::assertStopped($runId, false);
            SystemdWorkerBoundary::assertStopped($runId, true);
        }
        $reference = RunFileSearch::query()->findOrFail($runId);
        app(FileSearchProviderLock::class)->exclusive($reference->getAttribute('provider_project_key'), function () use ($runId, $incident): void {
            DB::transaction(function () use ($runId, $incident): void {
                $run = AnalysisRun::query()->findOrFail($runId);
                Project::query()->whereKey($run->project_id)->lockForUpdate()->firstOrFail();
                $run = AnalysisRun::query()->whereKey($runId)->lockForUpdate()->firstOrFail();
                $p = RunFileSearch::query()->whereKey($runId)->lockForUpdate()->firstOrFail();
                $control = $p->providerControl()->lockForUpdate()->firstOrFail();
                $science = RunScientificProcessing::query()->whereKey($runId)->lockForUpdate()->first();
                $receipt = $this->receipt($p);
                if ($this->verified($p)) {
                    return;
                }
                $this->need($p->preparation_status->value === 'needs_review' && $p->cleanup_status->value === 'not_requested'
                    && $p->getAttribute('error_code') === 'document_session_or_result_lost'
                    && $p->getAttribute('lease_token') === null && $control->getAttribute('busy_token') === null
                    && in_array($control->getAttribute('pause_code'), ['store_uncertain', 'document_uncertain'], true)
                    && $run->status === AnalysisRunStatus::Queued
                    && ($science === null || ($science->status === 'waiting' && $science->lease_token === null && $science->requests_reserved === 0
                            && ($science->snapshot['authorization_ref'] ?? null) === $receipt['authorization_sha256']))
                    && ! DB::table('jobs')->whereIn('queue', ['file-search-trial-'.$runId, 'scientific-trial-'.$runId])->exists());
                $roots = $p->operations()->whereNull('intent_id')->orderBy('id')->get();
                $this->need($roots->count() === 3 && $roots->pluck('kind')->map(fn ($k) => $k->value)->all() === ['create_store', 'start_upload', 'finish_upload']);
                foreach ($roots as $i => $root) {
                    $this->need($root->observations()->latest('id')->first()?->state->value === ($i === 2 ? 'uncertain' : 'confirmed'));
                }
                $other = FileSearchOperation::query()->whereNull('intent_id')->where('run_id', '!=', $runId)
                    ->whereHas('preparation', fn ($q) => $q->where('provider_project_key', $p->getAttribute('provider_project_key')))
                    ->whereDoesntHave('observations', fn ($q) => $q->whereIn('state', ['confirmed', 'rejected']))->get()
                    ->contains(fn ($root) => ! $this->verified($root->preparation));
                $this->need(! $other);
                $this->need($p->operations()->count() === 9
                    && $p->operations()->whereBetween('id', [$incident['first'], $incident['last']])->count() === 9);
                if ($runId === 2) {
                    $finish = $roots->firstWhere('id', 38);
                    $this->need($finish !== null && $finish->kind->value === 'finish_upload' && $finish->run_document_id === 8
                        && $finish->observations()->latest('id')->first()?->id === 42
                        && $p->run->runDocuments()->orderBy('position')->firstOrFail()->id === 8);
                }
                $this->importEvidence($p, $receipt);
                app(ScientificProcessing::class)->stopLocked($run, false);
                $run->transitionTo(AnalysisRunStatus::Cancelled);
                $run->save();
                $p->forceFill(['preparation_status' => 'cancelled', 'next_action_at' => null, 'error_code' => $incident['closed']])->save();
                // Deliberately leave cleanup status and cleaned_at unchanged: this was not cut B.
                $control->forceFill(['pause_code' => null, 'paused_until' => null])->save();
            });
        });
    }

    /** @return array{first:int,last:int,closed:string} */
    private function incident(int $runId): array
    {
        $this->need(isset(self::INCIDENTS[$runId]));

        return self::INCIDENTS[$runId];
    }

    /** Same accounting as admission: unresolved roots never age out, including archived uploads.
     * @return array<string,int>
     */
    private function capacitySummary(RunFileSearch $p): array
    {
        $policy = $p->execution_policy_snapshot;
        $now = CarbonImmutable::parse(DB::selectOne('select clock_timestamp() as instant')->instant);
        $roots = DB::table('file_search_operations as root')->join('run_file_search as prep', 'prep.run_id', '=', 'root.run_id')
            ->leftJoin('file_search_operations as observation', 'observation.intent_id', '=', 'root.id')
            ->where('prep.provider_project_key', $p->getAttribute('provider_project_key'))->whereNull('root.intent_id')
            ->groupBy('root.id')->select('root.id')
            ->selectRaw("MAX(CASE WHEN observation.state = 'dispatched' THEN 1 ELSE 0 END) AS crossed")
            ->selectRaw("MAX(CASE WHEN observation.state IN ('confirmed','rejected') THEN observation.created_at END) AS closed_at")->get();
        $used = $roots->filter(fn ($root) => $root->closed_at === null || ((int) $root->crossed === 1
            && CarbonImmutable::parse($root->closed_at)->gt($now->subSeconds($policy['request_window_seconds']))))->count();
        $future = $p->getAttribute('error_code') === $this->incident($p->run_id)['closed'] ? 0 : 8;

        return ['window_seconds' => $policy['request_window_seconds'], 'shared_limit' => $policy['max_requests_per_window'],
            'cleanup_reserve' => $policy['cleanup_request_reserve'], 'counted_roots' => $used,
            'unresolved_roots' => $roots->whereNull('closed_at')->count(), 'administrative_requests_to_import' => $future,
            'ordinary_remaining' => max(0, $policy['max_requests_per_window'] - $policy['cleanup_request_reserve'] - $used),
            'ordinary_remaining_after_import' => max(0, $policy['max_requests_per_window'] - $policy['cleanup_request_reserve'] - $used - $future),
            'shared_overage_after_import' => max(0, $used + $future - $policy['max_requests_per_window']),
            'shared_remaining_after_import' => max(0, $policy['max_requests_per_window'] - $used - $future)];
    }

    /** @phpstan-assert true $ok */
    private function need(bool $ok): void
    {
        if (! $ok) {
            throw new RuntimeException('administrative_closure_blocked');
        }
    }
}
