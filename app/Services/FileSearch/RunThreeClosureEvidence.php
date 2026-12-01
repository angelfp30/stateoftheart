<?php

namespace App\Services\FileSearch;

use App\Models\FileSearchOperation;
use App\Models\RunFileSearch;
use App\Models\RunScientificProcessing;
use App\Models\RunStage;
use App\Services\Operations\SupervisedTrialPacket as Packet;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/** Run 3 only. Shared by the predeployment inspector, offline runner and archive importer. */
final class RunThreeClosureEvidence
{
    public const SOURCE = 'f344024109ecb32cb556c0b8e2e21f3774159360';

    public const MAX_REQUESTS = 26;

    /** @return array<string,mixed> */
    public static function inspect(RunFileSearch $p): array
    {
        self::need($p->run_id === 3);
        $run = $p->run;
        $s = RunScientificProcessing::query()->findOrFail(3);
        $stages = RunStage::query()->where('run_id', 3)->orderBy('position')->get();
        $documents = $p->documents()->orderBy('run_document_id')->get();
        self::need($run->status->value === 'failed' && $p->preparation_status->value === 'cancelled'
            && $p->cleanup_status->value === 'running' && $p->cleaned_at === null && $p->lease_token === null
            && $s->status === 'failed' && $s->error_code === 'sensitive_payload_rejected'
            && $s->requests_reserved === 1 && $s->output_tokens_reserved === 2048 && $s->lease_token === null
            && $documents->count() === 7 && $stages->count() === 19
            && $stages->where('state', 'pending')->where('deliveries', 0)->count() === 18
            && $stages->where('state', 'failed')->where('stage', 'F2.4')->where('http_status', 200)->where('deliveries', 1)->count() === 1);
        self::need(! Storage::disk('local')->exists('private/file-search-trials/3/cut-B.json')
            && Storage::disk('scientific_products')->allFiles('3') === []);
        $roots = $p->operations()->whereNull('intent_id')->where(function ($q): void {
            $q->whereNull('error_code')->orWhere('error_code', '!=', 'administrative_evidence_imported');
        })->orderBy('id')->get();
        $unresolved = $roots->filter(fn ($r) => ! $r->observations()->whereIn('state', ['confirmed', 'rejected'])->exists());
        self::need($unresolved->count() <= 1);
        foreach ($unresolved as $root) {
            // Only the observed cleanup incident: never an unresolved upload or science send.
            self::need(in_array($root->kind->value, ['get_store', 'list_documents', 'get_document', 'delete_document', 'delete_store'], true)
                && $root->remote_store_name === $p->remote_store_name);
            if (in_array($root->kind->value, ['get_document', 'delete_document'], true)) {
                self::need($documents->contains(fn ($d) => $root->run_document_id === $d->run_document_id
                    && $root->remote_resource_name === $d->remote_document_name));
            } else {
                self::need($root->run_document_id === null && $root->remote_resource_name === $p->remote_store_name);
            }
        }
        $raw = $p->getRawOriginal();
        unset($raw['error_code'], $raw['updated_at']);
        $history = $p->operations()->where(function ($q): void {
            $q->whereNull('error_code')->orWhere('error_code', '!=', 'administrative_evidence_imported');
        })->orderBy('id')->get();
        $aBytes = Storage::disk('local')->get('private/file-search-trials/3/cut-A.json');
        $a = json_decode($aBytes, true, 64, JSON_THROW_ON_ERROR);
        self::need(($a['evidence']['manifest']['run_id'] ?? null) === 3 && ($a['evidence']['cut'] ?? null) === 'A'
            && ($a['sha256'] ?? null) === FileSearchTrial::fingerprint($a['evidence'])
            && ($a['evidence']['store'] ?? null) === $p->remote_store_name);
        self::need($a['evidence']['manifest']['project_id'] === $run->project_id
            && $a['evidence']['manifest']['owner_id'] === $run->project->user_id
            && $a['evidence']['manifest']['input_fingerprint'] === $run->input_fingerprint
            && $a['evidence']['manifest']['documents'] === $run->runDocuments()->orderBy('position')->get()
                ->map(fn ($d) => $d->only(['id', 'document_id', 'position', 'size_snapshot', 'sha256_snapshot']))->all()
            && ($s->snapshot['authorization_ref'] ?? null) === $a['evidence']['authorization_sha256']);
        $cutLastId = max(array_column($a['evidence']['journal'] ?? [], 'id') ?: [0]);
        self::need($cutLastId > 0);
        $cleanupRoots = $roots->filter(fn ($r) => $r->id > $cutLastId);
        self::need($cleanupRoots->every(fn ($r) => in_array($r->kind->value, ['get_store', 'list_documents', 'get_document', 'delete_document', 'delete_store'], true)));
        $bindings = $documents->map(function ($d): array {
            return ['run_document_id' => $d->run_document_id, 'name' => $d->remote_document_name,
                'display_name' => 'soa-'.$d->correlation_key, 'size_bytes' => $d->runDocument->size_snapshot,
                'mime_type' => 'application/pdf', 'status' => $d->status->value];
        })->all();
        foreach ($bindings as $b) {
            self::need(ResourceNames::document($b['name'], $p->remote_store_name)
                && in_array($b['status'], ['active', 'delete_pending', 'deleted'], true));
        }
        $other = FileSearchOperation::query()->whereNull('intent_id')->where('run_id', '!=', 3)
            ->whereHas('preparation', fn ($q) => $q->where('provider_project_key', $p->provider_project_key))
            ->whereDoesntHave('observations', fn ($q) => $q->whereIn('state', ['confirmed', 'rejected']))->get();
        $otherUnresolved = $other->contains(fn ($r) => ! app(RunOneAdministrativeClosure::class)->verified($r->preparation));
        $failedStage = $stages->firstWhere('state', 'failed');
        $now = DB::selectOne('select clock_timestamp() as instant')->instant;
        $policy = $p->execution_policy_snapshot;
        $usage = DB::selectOne("WITH roots AS (SELECT root.id, MAX(CASE WHEN obs.state='dispatched' THEN 1 ELSE 0 END) AS crossed,
            MAX(CASE WHEN obs.state IN ('confirmed','rejected') THEN obs.created_at END) AS closed_at
            FROM file_search_operations root JOIN run_file_search prep ON prep.run_id=root.run_id
            LEFT JOIN file_search_operations obs ON obs.intent_id=root.id
            WHERE prep.provider_project_key=? AND root.intent_id IS NULL GROUP BY root.id)
            SELECT count(*) FILTER (WHERE closed_at IS NULL OR (crossed=1 AND closed_at>clock_timestamp()-interval '15000 seconds')) AS used FROM roots", [$p->provider_project_key]);

        return ['version' => 1, 'run' => 3, 'observed_at' => $now, 'provider_project_key' => $p->provider_project_key,
            'store' => $p->remote_store_name, 'documents' => $bindings,
            'canonical' => ['run' => self::digest($run->getRawOriginal()), 'preparation' => self::digest($raw),
                'science' => self::digest($s->getRawOriginal()), 'stages' => self::digest($stages->map->getRawOriginal()->all()),
                'bindings' => self::digest($documents->map->getRawOriginal()->all()),
                'operations' => self::digest($history->map->getRawOriginal()->all()), 'operation_rows' => $history->count(),
                'cut_a' => hash('sha256', $aBytes), 'authorization' => $a['evidence']['authorization_sha256']],
            'manifest' => $a['evidence']['manifest'], 'root_ids' => $roots->pluck('id')->all(),
            'historical_unresolved' => $unresolved->map(fn ($r) => ['id' => $r->id, 'kind' => $r->kind->value,
                'resource' => $r->remote_resource_name, 'last_state' => $r->observations()->latest('id')->first()?->state->value ?? 'prepared'])->values()->all(),
            'cut_a_used' => $a['evidence']['used'],
            'science_charge' => ['key' => 'science:'.$failedStage->id, 'request_sha256' => $failedStage->request_sha256,
                'generation' => $s->generation, 'operator' => $a['evidence']['manifest']['operator']],
            'cleanup_root_count' => $cleanupRoots->count(),
            'provider_free' => $p->providerControl->busy_token === null && $p->providerControl->pause_code === null,
            'other_unresolved' => $otherUnresolved,
            'queued_jobs' => DB::table('jobs')->whereIn('queue', ['file-search-trial-3', 'scientific-trial-3'])->count(),
            'next_request_at' => $p->providerControl->next_request_at,
            'shared_remaining' => max(0, $policy['max_requests_per_window'] - (int) $usage->used),
            'policy' => $policy];
    }

    /** @param array<string,mixed> $snapshot
     * @param  array<string,mixed>  $packet
     * @param  array<string,mixed>  $envelope
     * @return array<string,mixed>
     */
    public static function authority(array $snapshot, array $packet, array $envelope, string $public, string $journal, string $pin, bool $testing): array
    {
        Packet::verify($packet, $envelope, $public, $pin, allowExpired: true);
        $m = $envelope['manifest'];
        self::need($snapshot['run'] === 3 && $m === $snapshot['manifest'] && $m['run_id'] === 3
            && $snapshot['provider_project_key'] === $m['provider_project_key']
            && $packet['release_sha'] === self::SOURCE && ($testing || $envelope['purpose'] === 'file-search-live-v1')
            && new \DateTimeImmutable($m['expires_at']) < new \DateTimeImmutable($snapshot['observed_at'])
            && count($m['documents']) === 7 && $snapshot['provider_free'] === true && $snapshot['queued_jobs'] === 0 && $snapshot['other_unresolved'] === false
            && OperationalPolicy::validate($snapshot['policy']) === OperationalPolicy::validate($m['policy']));
        $used = [];
        $phase = -1;
        self::need(str_ends_with($journal, "\n"));
        foreach (explode("\n", rtrim($journal, "\n")) as $i => $line) {
            $state = json_decode($line, true, 64, JSON_THROW_ON_ERROR);
            $position = array_search($state['phase'] ?? null, ['preparation', 'science', 'cleanup_only'], true);
            self::need(array_keys($state) === ['authorization', 'sequence', 'phase', 'used', 'last_end']
                && $state['sequence'] === $i && $state['authorization'] === $snapshot['canonical']['authorization']
                && $position !== false && $position >= $phase && is_array($state['used'])
                && array_intersect_key($state['used'], $used) === $used);
            $used = $state['used'];
            $phase = $position;
        }
        self::need($phase === 2 && count(array_filter($used, 'is_array')) === 1
            && array_intersect_key($used, $snapshot['cut_a_used']) === $snapshot['cut_a_used']);
        foreach ($used as $id => $value) {
            if (is_array($value)) {
                $charge = $snapshot['science_charge'];
                self::need($id === $charge['key'] && ($value['request_sha256'] ?? null) === $charge['request_sha256']
                    && ($value['generation'] ?? null) === $charge['generation'] && ($value['operator'] ?? null) === $charge['operator']
                    && is_string($value['lease_token'] ?? null) && preg_match('/\A[0-9a-f-]{36}\z/', $value['lease_token']) === 1);
            }
            self::need(is_array($value) || (in_array($value, ['preparation', 'cleanup'], true) && in_array((int) $id, $snapshot['root_ids'], true)));
        }
        $journalCleanup = count(array_filter($used, fn ($v) => $v === 'cleanup'));
        $cleanup = max($journalCleanup, $snapshot['cleanup_root_count']);
        $maximum = min(self::MAX_REQUESTS, $m['budgets']['cleanup'] - $cleanup, $m['budgets']['total'] - count($used) - max(0, $cleanup - $journalCleanup), $snapshot['shared_remaining']);
        $worst = 12 + 2 * count(array_filter($snapshot['documents'], fn ($d) => $d['status'] !== 'deleted'));
        self::need($maximum >= $worst && $snapshot['policy']['min_request_interval_seconds'] === 20
            && $snapshot['policy']['max_requests_per_window'] === 126 && $snapshot['policy']['request_window_seconds'] === 15000);

        return ['max_requests' => $maximum, 'cleanup_used' => $cleanup, 'journal_sha256' => hash('sha256', $journal),
            'packet_sha256' => self::digest($packet)];
    }

    /** @param array<string,mixed> $body
     * @param  array<string,mixed>  $snapshot
     * @return array<string,mixed>
     */
    public static function project(array $body, int $status, string $kind, string $resource, array $snapshot): array
    {
        if ($status === 404) {
            self::need($kind !== 'LIST' && ($body['error']['code'] ?? null) === 404 && ($body['error']['status'] ?? null) === 'NOT_FOUND');

            return ['error' => ['code' => 404, 'status' => 'NOT_FOUND']];
        }
        self::need($status === 200 && ! isset($body['error']));
        if ($kind === 'DELETE') {
            self::need($body === []);

            return [];
        }
        if ($kind === 'LIST') {
            $documents = array_key_exists('documents', $body) ? $body['documents'] : [];
            self::need(($body['nextPageToken'] ?? '') === '' && is_array($documents) && array_is_list($documents));
            $items = [];
            foreach ($documents as $document) {
                $items[] = self::project($document, 200, 'GET', $document['name'] ?? '', $snapshot);
            }
            self::need(count($items) <= 7 && count(array_unique(array_column($items, 'name'))) === count($items));

            return ['documents' => $items];
        }
        self::need(($body['name'] ?? null) === $resource);
        if ($resource === $snapshot['store']) {
            return ['name' => $resource];
        }
        $matches = array_values(array_filter($snapshot['documents'], fn ($d) => $d['name'] === $resource));
        self::need(count($matches) === 1);
        $d = $matches[0];
        self::need($d['status'] !== 'deleted' && ($body['displayName'] ?? null) === $d['display_name']
            && (string) ($body['sizeBytes'] ?? '') === (string) $d['size_bytes']
            && ($body['mimeType'] ?? null) === 'application/pdf' && ($body['state'] ?? null) === 'STATE_ACTIVE'
            && (! isset($body['parent']) || $body['parent'] === $snapshot['store']));

        return ['name' => $resource, 'displayName' => $d['display_name'], 'sizeBytes' => (string) $d['size_bytes'],
            'mimeType' => 'application/pdf', 'state' => 'STATE_ACTIVE'];
    }

    /** @param array<string,mixed> $snapshot
     * @param  array<string,mixed>  $receipt
     * @param  callable(string):string  $read
     */
    public static function validate(array $snapshot, array $receipt, callable $read, bool $testing = false): void
    {
        $packet = json_decode($read('packet.json'), true, 64, JSON_THROW_ON_ERROR);
        $envelope = json_decode($read('approved.json'), true, 64, JSON_THROW_ON_ERROR);
        $approved = $read('approved.json');
        self::need(hash('sha256', $approved) === $snapshot['canonical']['authorization']);
        $authority = self::authority($snapshot, $packet, $envelope, $read('authority.pub'), $read('state.jsonl'),
            $testing ? hash('sha256', $read('authority.pub')) : FileSearchTrialAuthorization::authoritySha256(), $testing);
        $approval = json_decode($read('authorization.json'), true, 64, JSON_THROW_ON_ERROR);
        self::need(is_array($receipt['steps'] ?? null) && array_is_list($receipt['steps']));
        self::need(($receipt['version'] ?? null) === 1 && ($receipt['run'] ?? null) === 3
            && $receipt['snapshot_sha256'] === self::digest($snapshot) && $receipt['journal_sha256'] === $authority['journal_sha256']
            && $receipt['authorization_sha256'] === hash('sha256', $read('authorization.json'))
            && $approval['run'] === 3 && $approval['snapshot_sha256'] === self::digest($snapshot)
            && is_int($approval['max_requests']) && $approval['max_requests'] > 0 && $approval['max_requests'] <= $authority['max_requests']
            && preg_match('/\A[a-z_][a-z0-9_-]{0,31}\z/', $approval['actor']) === 1
            && $approval['consent'] === 'DELETE-RUN-3:'.self::digest($snapshot).':'.$approval['max_requests']);
        $start = new \DateTimeImmutable($approval['issued_at']);
        $end = new \DateTimeImmutable($approval['expires_at']);
        self::need($end > $start && $end->getTimestamp() - $start->getTimestamp() <= 1800
            && $start >= new \DateTimeImmutable($snapshot['observed_at']) && count($receipt['steps']) <= $approval['max_requests']);
        $index = 0;
        $last = null;
        $take = function (string $kind, string $resource, array $statuses) use (&$index, &$last, $receipt, $read, $snapshot, $start, $end): array {
            self::need(isset($receipt['steps'][$index]) && is_array($receipt['steps'][$index]));
            $step = $receipt['steps'][$index];
            $attempt = json_decode($read('attempt-'.$index.'.json'), true, 64, JSON_THROW_ON_ERROR);
            $http = json_decode($read('http-'.$index.'.json'), true, 64, JSON_THROW_ON_ERROR);
            $result = json_decode($read('result-'.$index.'.json'), true, 64, JSON_THROW_ON_ERROR);
            $body = json_decode($read('evidence-'.$index.'.json'), true, 64, JSON_THROW_ON_ERROR);
            $at = new \DateTimeImmutable($step['at']);
            $ended = new \DateTimeImmutable($step['ended_at']);
            self::need($attempt === ['index' => $index, 'kind' => $kind, 'resource' => $resource, 'at' => $step['at']]
                && $step['kind'] === $kind && $step['resource'] === $resource && in_array($step['status'], $statuses, true)
                && $http === $step && $result === array_diff_key($step, ['evidence_sha256' => true]) && $step['evidence_sha256'] === hash('sha256', $read('evidence-'.$index.'.json'))
                && preg_match('/\A[0-9a-f]{64}\z/', $step['response_sha256']) === 1 && is_int($step['response_bytes'])
                && $step['response_bytes'] >= 2 && $step['response_bytes'] <= 1048576
                && $at >= $start && $ended >= $at && $ended <= $end && $ended <= new \DateTimeImmutable('+5 minutes')
                && ($last === null || (float) $at->format('U.u') >= (float) $last->format('U.u') + 20));
            self::need(self::project($body, $step['status'], $kind, $resource, $snapshot) === $body);
            $last = $ended;
            $index++;

            return ['status' => $step['status'], 'body' => $body];
        };
        self::walk($snapshot, $take);
        self::need($index === count($receipt['steps']));
    }

    /** @param array<string,mixed> $snapshot
     * @param  callable(string,string,array<int,int>):array<string,mixed>  $take
     */
    public static function walk(array $snapshot, callable $take): void
    {
        $store = $snapshot['store'];
        $initial = $take('GET', $store, [200, 404]);
        $listed = [];
        if ($initial['status'] === 200) {
            $listed = array_column($take('LIST', $store, [200])['body']['documents'], 'name');
        }
        foreach ($snapshot['documents'] as $document) {
            $name = $document['name'];
            $get = $take('GET', $name, [200, 404]);
            self::need(($get['status'] === 200) === in_array($name, $listed, true));
            if ($get['status'] === 200) {
                $take('DELETE', $name, [200]);
                $take('GET', $name, [404]);
            }
        }
        if ($initial['status'] === 200) {
            self::need($take('LIST', $store, [200])['body']['documents'] === []);
            $take('DELETE', $store, [200]);
        }
        $take('GET', $store, [404]);
    }

    /** @param array<mixed> $value */
    public static function digest(array $value): string
    {
        return hash('sha256', Packet::json($value));
    }

    /** @phpstan-assert true $ok */
    public static function need(bool $ok): void
    {
        if (! $ok) {
            throw new RuntimeException('run_three_administrative_evidence_invalid');
        }
    }
}
