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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/** One incident only. No HTTP, renewed permission, synthetic confirmation or counter refund. */
final class RunOneAdministrativeClosure
{
    public const CLOSED = 'administratively_closed_run_1';

    private const DIRECTORY = '/etc/stateoftheart/incidents/run-1';

    public function __construct(private readonly ?string $testingDirectory = null)
    {
        if ($testingDirectory !== null && ! app()->environment('testing')) {
            throw new RuntimeException('administrative_test_path_forbidden');
        }
    }

    /** Safe metadata for preparing the separately approved root-owned closure receipt. */
    /** @return array<string,mixed> */
    public function inspect(): array
    {
        $p = RunFileSearch::query()->findOrFail(1);

        return ['run' => 1, 'provider_project_key' => $p->getAttribute('provider_project_key'),
            'store' => $p->remote_store_name, 'operations_sha256' => $this->history(),
            'operation_rows' => $p->operations()->count(), 'preparation' => $p->preparation_status->value,
            'administratively_closed' => $p->getAttribute('error_code') === self::CLOSED];
    }

    private function history(): string
    {
        $rows = FileSearchOperation::query()->where('run_id', 1)->where('id', '<=', 9)->orderBy('id')->get()
            ->map(fn ($row) => $row->getRawOriginal())->all();

        return hash('sha256', SupervisedTrialPacket::json($rows));
    }

    /** The archive must remain installed for subsequent cleanup of other runs. */
    public function verified(RunFileSearch $p): bool
    {
        if ($p->run_id !== 1 || $p->preparation_status->value !== 'cancelled'
            || $p->getAttribute('error_code') !== self::CLOSED) {
            return false;
        }
        try {
            $r = $this->receipt($p);
            $this->need($p->operations()->count() === 33);
            foreach ($r['steps'] as $i => $step) {
                $root = $p->operations()->whereNull('intent_id')->where('request_fingerprint', $this->importFingerprint($i))->firstOrFail();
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
        $r = json_decode($this->read('closure.json'), true, 32, JSON_THROW_ON_ERROR);
        $packet = json_decode($this->read('packet.json'), true, 32, JSON_THROW_ON_ERROR);
        $approved = $this->read('approved.json');
        $envelope = json_decode($approved, true, 32, JSON_THROW_ON_ERROR);
        $key = $this->read('authority.pub');
        $pin = app()->environment('testing') ? hash('sha256', $key) : FileSearchTrialAuthorization::authoritySha256();
        SupervisedTrialPacket::verify($packet, $envelope, $key, $pin, allowExpired: true);
        $m = $envelope['manifest'];
        $this->need(app()->environment('testing') || $envelope['purpose'] === 'file-search-live-v1');
        $this->need(($r['version'] ?? null) === 1 && ($r['run'] ?? null) === 1 && $m['run_id'] === 1
            && $r['provider_project_key'] === $p->getAttribute('provider_project_key')
            && $r['provider_project_key'] === $m['provider_project_key']
            && $r['store'] === $p->remote_store_name && ResourceNames::store($r['store'])
            && ResourceNames::document($r['document'], $r['store'])
            && $m['project_id'] === $p->run->project_id && $m['owner_id'] === $p->run->project->user_id
            && $m['input_fingerprint'] === $p->run->input_fingerprint
            && $r['authorization_sha256'] === hash('sha256', $approved)
            && $r['journal_sha256'] === hash('sha256', $this->read('state.jsonl'))
            && $r['operations_sha256'] === $this->history()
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
            $bytes = $this->read('evidence-'.$i.'.json');
            $this->need(hash('sha256', $bytes) === $step['evidence_sha256']);
            $body = json_decode($bytes, true, 32, JSON_THROW_ON_ERROR);
            if ($i === 0) {
                $this->need(($body['name'] ?? null) === $r['store']);
            } elseif ($i === 1 || $i === 5) {
                $items = $body['documents'] ?? [];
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
        $rows = explode("\n", rtrim($this->read('state.jsonl'), "\n"));
        $lastUsed = [];
        foreach ($rows as $i => $line) {
            $state = json_decode($line, true, 32, JSON_THROW_ON_ERROR);
            $this->need($state['sequence'] === $i && $state['authorization'] === $r['authorization_sha256']
                && $state['phase'] === 'preparation' && array_diff_assoc($lastUsed, $state['used']) === []);
            $lastUsed = $state['used'];
        }
        $this->need(count($rows) === 7 && count($lastUsed) === 3 && array_unique(array_values($lastUsed)) === ['preparation']);
        $this->need(array_map('intval', array_keys($lastUsed)) === FileSearchOperation::query()->where('run_id', 1)->where('id', '<=', 9)->whereNull('intent_id')->orderBy('id')->pluck('id')->all());

        return $r;
    }

    private function importFingerprint(int $index): string
    {
        return hash('sha256', 'administrative-import:'.hash('sha256', $this->read('closure.json')).':'.$index);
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
            $base = ['run_id' => 1, 'run_document_id' => $document ? $documentId : null,
                'subject_key' => $document ? 'document:'.$documentId : 'store', 'kind' => $kind,
                'remote_store_name' => $receipt['store'], 'remote_resource_name' => $step['resource'],
                'request_fingerprint' => $this->importFingerprint($i), 'error_code' => 'administrative_evidence_imported'];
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

    private function read(string $file): string
    {
        $dir = $this->testingDirectory ?? self::DIRECTORY;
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

    public function close(string $digest, string $confirmation): void
    {
        $this->need(preg_match('/\A[0-9a-f]{64}\z/', $digest) === 1 && $confirmation === 'CLOSE-RUN-1:'.$digest);
        $this->need(hash_equals($digest, hash('sha256', $this->read('closure.json'))));
        if (! app()->environment('testing')) {
            $this->need(PHP_SAPI === 'cli' && PHP_OS_FAMILY === 'Linux'
                && (posix_getpwuid(posix_geteuid())['name'] ?? null) === 'stateoftheart-worker');
            SystemdWorkerBoundary::assertStopped(1, false);
            SystemdWorkerBoundary::assertStopped(1, true);
        }
        $reference = RunFileSearch::query()->findOrFail(1);
        app(FileSearchProviderLock::class)->exclusive($reference->getAttribute('provider_project_key'), function (): void {
            DB::transaction(function (): void {
                $run = AnalysisRun::query()->findOrFail(1);
                Project::query()->whereKey($run->project_id)->lockForUpdate()->firstOrFail();
                $run = AnalysisRun::query()->whereKey(1)->lockForUpdate()->firstOrFail();
                $p = RunFileSearch::query()->whereKey(1)->lockForUpdate()->firstOrFail();
                $control = $p->providerControl()->lockForUpdate()->firstOrFail();
                $science = RunScientificProcessing::query()->whereKey(1)->lockForUpdate()->first();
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
                    && ! DB::table('jobs')->whereIn('queue', ['file-search-trial-1', 'scientific-trial-1'])->exists());
                $roots = $p->operations()->whereNull('intent_id')->get();
                $this->need($roots->count() === 3 && $roots->pluck('kind')->map(fn ($k) => $k->value)->all() === ['create_store', 'start_upload', 'finish_upload']);
                foreach ($roots as $i => $root) {
                    $this->need($root->observations()->latest('id')->first()?->state->value === ($i === 2 ? 'uncertain' : 'confirmed'));
                }
                $other = FileSearchOperation::query()->whereNull('intent_id')->where('run_id', '!=', 1)
                    ->whereHas('preparation', fn ($q) => $q->where('provider_project_key', $p->getAttribute('provider_project_key')))
                    ->whereDoesntHave('observations', fn ($q) => $q->whereIn('state', ['confirmed', 'rejected']))->exists();
                $this->need(! $other);
                $this->need($p->operations()->count() === 9);
                $this->importEvidence($p, $receipt);
                app(ScientificProcessing::class)->stopLocked($run, false);
                $run->transitionTo(AnalysisRunStatus::Cancelled);
                $run->save();
                $p->forceFill(['preparation_status' => 'cancelled', 'next_action_at' => null, 'error_code' => self::CLOSED])->save();
                // Deliberately leave cleanup status and cleaned_at unchanged: this was not cut B.
                $control->forceFill(['pause_code' => null, 'paused_until' => null])->save();
            });
        });
    }

    /** @phpstan-assert true $ok */
    private function need(bool $ok): void
    {
        if (! $ok) {
            throw new RuntimeException('administrative_closure_blocked');
        }
    }
}
