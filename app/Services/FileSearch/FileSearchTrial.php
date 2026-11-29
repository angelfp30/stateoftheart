<?php

namespace App\Services\FileSearch;

use App\Enums\AnalysisRunStatus;
use App\Models\AnalysisRun;
use App\Models\FileSearchProviderControl;
use App\Models\RunFileSearch;
use App\Models\RunScientificProcessing;
use App\Models\RunStage;
use App\Services\Analysis\AnalysisConfiguration;
use App\Services\Analysis\ScientificContext;
use App\Services\Analysis\ScientificProcessing;
use App\Services\Analysis\ScientificProfile;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/** Shared bounded trial controls. Signed approval and simulation artifacts are disjoint. */
final class FileSearchTrial
{
    /** @var array<string, mixed>|null */
    private ?array $manifest = null;

    private ?string $operator = null;

    private ?FileSearchTrialAuthorization $authorization = null;

    public function integrated(): bool
    {
        return $this->signed() && ($this->manifest['version'] ?? null) === 2;
    }

    public function authorizationHash(): ?string
    {
        return $this->authorization?->hash();
    }

    public function signed(): bool
    {
        return $this->authorization !== null;
    }

    public function assertSignedEnvironment(): void
    {
        if ($this->authorization === null) {
            throw new FileSearchCoordinationException('trial_permission_required');
        }
        $this->authorization->manifest();
        $this->authorization->assertOperator($this->operator ?? '');
    }

    /** Load only an already approved authorization; never issue or initialize its state. */
    public function attachAuthorization(FileSearchTrialAuthorization $authorization, string $operator): void
    {
        if ($this->manifest !== null || config('file_search.simulate_trial') === true) {
            throw new FileSearchCoordinationException('trial_permission_separation');
        }
        try {
            $manifest = $authorization->manifest();
            $this->authorization = $authorization;
            $this->manifest = $manifest;
            $this->operator = $operator;
            $this->validateManifest($manifest, $operator);
            $this->state(static fn (array &$state) => null);
        } catch (Throwable) {
            $this->authorization = null;
            $this->manifest = null;
            $this->operator = null;
            throw new FileSearchCoordinationException('trial_attach_blocked');
        }
    }

    /** Private evidence projection, including terminal state without granting a send.
     * @return array<string, mixed>
     */
    public function evidence(int $runId): array
    {
        $this->identity($runId);

        return $this->state(fn (array &$state) => [
            'authorization_sha256' => $this->authorization?->hash() ?? self::fingerprint($this->manifest),
            'approval_purpose' => $this->authorization?->purpose() ?? 'file-search-simulation-v1',
            'transport' => app()->environment('testing') ? 'http_fake' : 'live',
            'manifest' => $this->manifest, 'phase' => $state['phase'], 'used' => $state['used'],
            'last_end' => $state['last_end'],
        ]);
    }

    public static function requested(): bool
    {
        return config('file_search.simulate_trial') === true || app(self::class)->manifest !== null;
    }

    /** An unscoped gateway cannot bypass an issued artifact by starting another worker. */
    public static function artifactExists(): bool
    {
        return Storage::disk('local')->files('testing/file-search-trials') !== [];
    }

    public static function logicalSeconds(): int
    {
        return self::requested() ? 80 : 55;
    }

    public static function leaseSeconds(): int
    {
        return self::requested() ? 105 : FileSearchAdmission::LEASE_SECONDS;
    }

    /** @return array<string, int|null> */
    public static function policy(): array
    {
        if (app(self::class)->integrated()) {
            return app(self::class)->manifest['policy'];
        }

        return array_replace(OperationalPolicy::inventorySimulation(), [
            'min_request_interval_seconds' => 20, 'max_requests_per_window' => 126,
            'request_window_seconds' => 10800, 'document_window_seconds' => 600,
            'preparation_window_seconds' => 7200, 'cleanup_request_reserve' => 40,
        ]);
    }

    /** @return array<string, mixed> */
    public static function configuration(): array
    {
        // All four old simulation guards remain mandatory, including endpoint exclusions.
        if (! app(self::class)->signed()) {
            self::environment();
        }

        return AnalysisConfiguration::documentSimulation();
    }

    private static function environment(): void
    {
        FileSearchSimulation::assertInventoryEnabled();
        FileSearchSimulation::assertCleanupEnabled();
        if (config('file_search.simulate_trial') !== true) {
            throw new FileSearchCoordinationException('trial_simulation_required');
        }
    }

    /** Only fixture code may issue this testing artifact, for a new run without preparation.
     * @param  array<string, mixed>  $manifest
     */
    public function installSimulation(#[\SensitiveParameter] array $manifest, string $operator): void
    {
        self::environment();
        if ($this->manifest !== null || self::artifactExists() || ! is_int($manifest['run_id'] ?? null)) {
            throw new FileSearchCoordinationException('trial_not_new');
        }
        $this->validateManifest($manifest, $operator);
        $run = AnalysisRun::query()->with(['project', 'runDocuments.document'])->findOrFail($manifest['run_id']);
        if ($run->fileSearch !== null || $run->created_at->lt($this->now()->subMinutes(5))) {
            throw new FileSearchCoordinationException('trial_not_new');
        }
        $path = $this->path($run->id);
        $disk = Storage::disk('local');
        $disk->makeDirectory(dirname($path));
        $handle = @fopen($disk->path($path), 'x+b');
        if ($handle === false) {
            throw new FileSearchCoordinationException('trial_already_issued');
        }
        try {
            $bytes = json_encode(['manifest' => $manifest, 'phase' => 'preparation', 'used' => [], 'last_end' => null], JSON_THROW_ON_ERROR);
            if (fwrite($handle, $bytes) !== strlen($bytes) || ! fflush($handle)) {
                throw new FileSearchCoordinationException('trial_storage');
            }
        } finally {
            fclose($handle);
        }
        $this->manifest = $manifest;
        $this->operator = $operator;
    }

    /** Reattach a worker to the same immutable artifact; never refresh limits or dates. */
    public function attachSimulation(int $runId, string $operator, string $expectedHash): void
    {
        self::environment();
        try {
            $state = json_decode(Storage::disk('local')->get($this->path($runId)), true, 32, JSON_THROW_ON_ERROR);
            $manifest = $state['manifest'];
            if (! is_array($manifest) || ($manifest['run_id'] ?? null) !== $runId
                || ! hash_equals($expectedHash, self::fingerprint($manifest))) {
                throw new FileSearchCoordinationException('trial_binding');
            }
            $this->validateManifest($manifest, $operator);
            $this->manifest = $manifest;
            $this->operator = $operator;
            // Attaching grants no send. It also allows explicit revocation after expiry.
            $this->state(static fn (array &$state) => null);
        } catch (Throwable) {
            $this->manifest = null;
            $this->operator = null;
            throw new FileSearchCoordinationException('trial_attach_blocked');
        }
    }

    /** @param array<string, mixed> $manifest */
    public static function fingerprint(array $manifest): string
    {
        return hash('sha256', json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    public function runId(): int
    {
        if ($this->manifest === null) {
            throw new FileSearchCoordinationException('trial_permission_required');
        }

        return $this->manifest['run_id'];
    }

    public static function entry(int $runId, bool $cleanup = false): void
    {
        if (app(self::class)->signed()) {
            app(FileSearchTrialWorker::class)->assertRun($runId);
        }
        $policy = RunFileSearch::query()->find($runId)?->execution_policy_snapshot;
        if (self::requested() || ($policy !== null && OperationalPolicy::validate($policy) === self::policy())) {
            $trial = app(self::class);
            $phase = $trial->inspect($runId);
            if ($cleanup) {
                $trial->stopPreparation($runId);
            } elseif ($phase !== 'preparation') {
                throw new FileSearchCoordinationException('trial_cleanup_only');
            }
            if ($trial->signed()) {
                $trial->state(function (array &$state) use ($cleanup, $trial): void {
                    if ($state['phase'] === 'revoked') {
                        throw new FileSearchCoordinationException('trial_revoked');
                    }
                    if (count($state['used']) >= $trial->budget('total') || count(array_filter($state['used'], fn ($value) => $value === ($cleanup ? 'cleanup' : 'preparation'))) >= $trial->budget($cleanup ? 'cleanup' : 'preparation')) {
                        throw new FileSearchCoordinationException('trial_budget_or_pacing');
                    }
                });
            }
        }
    }

    /** Revocation/expiry block new requests, never preservation of an already sent result. */
    public function identity(int $runId): void
    {
        if (! $this->signed()) {
            self::environment();
        } else {
            app(FileSearchTrialWorker::class)->assertRun($runId);
        }
        if ($this->manifest === null || $this->manifest['run_id'] !== $runId) {
            throw new FileSearchCoordinationException('trial_permission_required');
        }
        $this->validateManifest($this->manifest, $this->operator ?? '');
        $this->state(static fn (array &$state) => null);
    }

    public function inspect(int $runId): string
    {
        $this->identity($runId);

        return $this->state(function (array &$state) use ($runId): string {
            $preparation = RunFileSearch::query()->find($runId);
            $now = $this->now();
            if ($state['phase'] === 'revoked') {
                throw new FileSearchCoordinationException('trial_revoked');
            }
            if ($now->gte(CarbonImmutable::parse($state['manifest']['expires_at']))) {
                throw new FileSearchCoordinationException('trial_expired_needs_review');
            }
            if (! $this->integrated() && $this->signed() && CarbonImmutable::parse($this->manifest['issued_at'])->addSeconds(7200)->lte($now)) {
                $state['phase'] = 'cleanup_only';
            }
            if (! $this->integrated() && $preparation !== null && ($preparation->preparation_status->value === 'ready'
                || in_array($preparation->preparation_status->value, ['needs_review', 'failed', 'cancelled', 'paused'], true)
                || $preparation->cleanup_status->value !== 'not_requested'
                || $preparation->getAttribute('requested_at')->addSeconds(7200)->lte($now)
                || count(array_filter($state['used'], fn ($value) => $value === 'preparation')) >= 86
                || ($preparation->getAttribute('lease_token') === null && $preparation->operations()->whereNull('intent_id')->whereHas('observations', fn ($q) => $q->where('state', 'dispatched'))->count() >= 86))) {
                $state['phase'] = 'cleanup_only';
            }

            if ($this->integrated() && $state['phase'] === 'preparation'
                && CarbonImmutable::parse($this->manifest['issued_at'])->addSeconds($this->manifest['windows']['preparation'])->lte($now)) {
                $state['phase'] = 'cleanup_only';
            }

            return $state['phase'];
        });
    }

    public function stopPreparation(int $runId): void
    {
        $this->inspect($runId);
        $this->state(function (array &$state): void {
            // The inspection above released its lock. A concurrent revocation is terminal.
            if ($state['phase'] === 'revoked') {
                throw new FileSearchCoordinationException('trial_revoked');
            }
            if ($this->now()->gte(CarbonImmutable::parse($state['manifest']['expires_at']))) {
                throw new FileSearchCoordinationException('trial_expired_needs_review');
            }
            $state['phase'] = 'cleanup_only';
        });
    }

    /** Scheduling never extends permission or prevents preservation of an in-flight result. */
    public function continuationAt(int $runId, CarbonImmutable $next): ?CarbonImmutable
    {
        try {
            if ($this->inspect($runId) !== 'preparation') {
                return null;
            }
            $preparation = RunFileSearch::query()->findOrFail($runId);
            $deadline = $preparation->getAttribute('requested_at')->addSeconds(7200)
                ->min(CarbonImmutable::parse($this->manifest['expires_at']));
            if ($this->signed()) {
                $deadline = $deadline->min(CarbonImmutable::parse($this->manifest['issued_at'])->addSeconds(7200));
            }
            if ($next->gte($deadline)) {
                $this->stopPreparation($runId);

                return null;
            }

            return $next;
        } catch (FileSearchCoordinationException $exception) {
            if (in_array($exception->reason, ['trial_revoked', 'trial_expired_needs_review'], true)) {
                return null;
            }
            throw $exception;
        }
    }

    public function revoke(int $runId): void
    {
        // Revocation remains possible after expiry, without authorizing any HTTP.
        if (! $this->signed()) {
            self::environment();
        }
        if ($this->runId() !== $runId) {
            throw new FileSearchCoordinationException('trial_binding');
        }
        $this->state(function (array &$state): void {
            $state['phase'] = 'revoked';
        });
    }

    /** Bind a single send to the busy journal intent and exact route. No arbitrary gateway calls.
     * @param  array<string, mixed>  $profile
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $headers
     */
    public function beforeTransport(?int $runId, string $method, #[\SensitiveParameter] string $path, array $profile, array $data, array $headers): void
    {
        if ($runId === null) {
            throw new FileSearchCoordinationException('trial_permission_required');
        }
        if ($this->signed()) {
            app(FileSearchTrialWorker::class)->assertRun($runId);
        }
        $phase = $this->inspect($runId);
        $preparation = RunFileSearch::query()->findOrFail($runId);
        $control = $preparation->providerControl;
        if ($this->signed()) {
            app(FileSearchProviderLock::class)->assertCurrentProcess($preparation->getAttribute('provider_project_key'));
        }
        $intent = $control?->busyIntent;
        $cleanup = $preparation->cleanup_status->value !== 'not_requested';
        if ((! $cleanup && $phase !== 'preparation') || $control === null || $intent === null
            || $intent->run_id !== $runId || $control->getAttribute('busy_run_id') !== $runId
            || $control->getAttribute('busy_token') !== $preparation->getAttribute('lease_token')
            || $preparation->getAttribute('lease_expires_at')?->lte($this->now()) !== false
            || $intent->observations()->latest('id')->first()?->state->value !== 'dispatched'
            || $profile !== $this->manifest['profile']) {
            throw new FileSearchCoordinationException('trial_transport_blocked');
        }
        $store = $preparation->remote_store_name;
        $resource = $intent->getAttribute('remote_resource_name');
        $document = $intent->run_document_id === null ? null : $preparation->documents()->findOrFail($intent->run_document_id);
        $expected = match ($intent->kind->value) {
            'create_store' => ['POST', '/v1beta/fileSearchStores'],
            'start_upload', 'finish_upload' => ['POST', '/upload/v1beta/'.$store.':uploadToFileSearchStore'],
            'get_operation' => ['GET', '/v1beta/'.$document?->getAttribute('remote_operation_name')],
            'get_document' => ['GET', '/v1beta/'.($cleanup ? $resource : $document?->getAttribute('remote_document_name'))],
            'get_store' => ['GET', '/v1beta/'.$store],
            'list_documents' => ['GET', '/v1beta/'.$store.'/documents'],
            'delete_document', 'delete_store' => ['DELETE', '/v1beta/'.$resource],
            default => [],
        };
        if ($expected !== [$method, explode('?', $path, 2)[0]] || (! $cleanup && $method === 'DELETE')) {
            throw new FileSearchCoordinationException('trial_transport_blocked');
        }
        if (($intent->kind->value === 'create_store' && ($data['displayName'] ?? null) !== 'soa-'.$preparation->correlation_key)
            || ($intent->kind->value === 'start_upload' && (($data['displayName'] ?? null) !== 'soa-'.$document?->correlation_key
                || ($headers['X-Goog-Upload-Header-Content-Length'] ?? null) !== (string) $document?->runDocument->size_snapshot))) {
            throw new FileSearchCoordinationException('trial_transport_blocked');
        }
        $this->state(function (array &$state) use ($intent, $cleanup): void {
            // Recheck under the same lock that consumes this send, after all DB reads.
            // Another worker may have revoked/stopped the permission since inspect().
            if ($state['phase'] === 'revoked') {
                throw new FileSearchCoordinationException('trial_revoked');
            }
            if ($this->now()->gte(CarbonImmutable::parse($state['manifest']['expires_at']))) {
                throw new FileSearchCoordinationException('trial_expired_needs_review');
            }
            if (! $cleanup && $state['phase'] !== 'preparation') {
                throw new FileSearchCoordinationException('trial_cleanup_only');
            }
            if (isset($state['used'][$intent->id]) || count($state['used']) >= $this->budget('total')
                || count(array_filter($state['used'], fn ($value) => $value === ($cleanup ? 'cleanup' : 'preparation'))) >= $this->budget($cleanup ? 'cleanup' : 'preparation')
                || ($state['last_end'] !== null && CarbonImmutable::parse($state['last_end'])->addSeconds(20)->gt($this->now()))) {
                throw new FileSearchCoordinationException('trial_budget_or_pacing');
            }
            if ($this->integrated()) {
                $end = CarbonImmutable::parse($this->manifest['expires_at']);
                if (! $cleanup) {
                    $end = $end->min(CarbonImmutable::parse($this->manifest['issued_at'])->addSeconds($this->manifest['windows']['preparation']));
                }
                if ($this->now()->addSeconds($cleanup ? $this->manifest['profile']['limits']['request_timeout_seconds'] : self::logicalSeconds())->gt($end)) {
                    throw new FileSearchCoordinationException('trial_phase_window');
                }
            }
            // Durable before HTTP. A crash here never grants permission to resend this root.
            $state['used'][$intent->id] = $cleanup ? 'cleanup' : 'preparation';
        });
    }

    /** @param resource $pdf */
    public function verifyPdf(?int $runId, mixed $pdf): void
    {
        if ($runId === null) {
            throw new FileSearchCoordinationException('trial_permission_required');
        }
        $this->inspect($runId);
        $preparation = RunFileSearch::query()->findOrFail($runId);
        $selected = $preparation->providerControl?->busyIntent?->run_document_id;
        $document = $preparation->documents()->findOrFail($selected)->runDocument;
        $hash = hash_init('sha256');
        if (hash_update_stream($hash, $pdf) !== $document->size_snapshot
            || ! hash_equals($document->sha256_snapshot, hash_final($hash)) || ! rewind($pdf)) {
            throw new FileSearchCoordinationException('trial_pdf_binding');
        }
    }

    public function responseEnded(int $runId, ?string $retryAfter = null): void
    {
        $now = $this->now();
        $this->state(function (array &$state) use ($now): void {
            $state['last_end'] = $now->format('Y-m-d\TH:i:s.u\Z');
        });
        $restriction = $now->addSeconds(20);
        if ($this->integrated() && $retryAfter !== null) {
            if (ctype_digit($retryAfter) && (float) $retryAfter <= 86400) {
                $restriction = $restriction->max($now->addSeconds((int) $retryAfter));
            } else {
                $date = \DateTimeImmutable::createFromFormat(DATE_RFC7231, $retryAfter, new \DateTimeZone('GMT'));
                if ($date !== false && $date->getTimestamp() <= $now->getTimestamp() + 86400) {
                    $restriction = $restriction->max(CarbonImmutable::instance($date));
                }
            }
        }
        DB::transaction(function () use ($runId, $now, $restriction): void {
            $key = RunFileSearch::query()->findOrFail($runId)->getAttribute('provider_project_key');
            $control = FileSearchProviderControl::query()->whereKey($key)->lockForUpdate()->firstOrFail();
            $next = $restriction;
            $control->forceFill(['next_request_at' => $control->getAttribute('next_request_at')?->max($next) ?? $next, 'updated_at' => $now])->save();
        });
    }

    /** @param array<string, mixed> $manifest */
    private function validateManifest(array $manifest, string $operator): void
    {
        try {
            if (! is_int($manifest['run_id'] ?? null)) {
                throw new FileSearchCoordinationException('trial_binding');
            }
            $run = AnalysisRun::query()->with(['project', 'runDocuments.document'])->findOrFail($manifest['run_id']);
            $configuration = AnalysisConfiguration::validate($run->configuration_snapshot);
            $documents = $run->runDocuments->sortBy('position')->values()->map(fn ($d) => $d->only(['id', 'document_id', 'position', 'size_snapshot', 'sha256_snapshot']))->all();
            $now = $this->now();
            $issued = CarbonImmutable::parse($manifest['issued_at']);
            $expires = CarbonImmutable::parse($manifest['expires_at']);
            if ($this->signed()) {
                $this->authorization->assertOperator($operator);
                if ($run->created_at->lt($issued->subMinutes(5)) || preg_match('/\A[a-z_][a-z0-9_-]{0,31}\z/', $operator) !== 1) {
                    throw new FileSearchCoordinationException('trial_binding');
                }
                foreach (['issued_at', 'expires_at'] as $key) {
                    if (! is_string($manifest[$key]) || preg_match('/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{6}Z\z/', $manifest[$key]) !== 1) {
                        throw new FileSearchCoordinationException('trial_binding');
                    }
                }
            }
            if ((! $this->integrated() && array_keys($manifest) !== ['simulation_only', 'run_id', 'project_id', 'owner_id', 'operator', 'provider_project_key', 'input_fingerprint', 'profile', 'policy', 'documents', 'issued_at', 'expires_at'])
                || $manifest['simulation_only'] !== ! $this->signed() || $operator === '' || $manifest['operator'] !== $operator
                || $manifest['project_id'] !== $run->project_id || $manifest['owner_id'] !== $run->project->user_id
                || ! OperationalPolicy::validProjectKey($manifest['provider_project_key'])
                || $manifest['provider_project_key'] !== config('file_search.provider_project_key')
                || $manifest['input_fingerprint'] !== $run->input_fingerprint || (! $this->integrated() && count($documents) !== 5) || $manifest['documents'] !== $documents
                || $manifest['profile'] !== $configuration['indexing_profile'] || $configuration !== self::configuration()
                || $manifest['policy'] !== self::policy() || config('file_search.operational_policy') !== self::policy()
                || $configuration['processing_enabled'] !== false || (! $this->integrated() && ($run->status->value !== 'queued' || $run->started_at !== null))
                || $issued->gt($now) || $expires->diffInSeconds($issued, true) !== (float) ($this->integrated() ? array_sum($manifest['windows']) : 10800) || $expires->lte($issued)) {
                throw new FileSearchCoordinationException('trial_binding');
            }
            if ($this->integrated()) {
                $this->validateIntegrated($manifest);
            }
            foreach ($run->runDocuments as $selected) {
                if ($selected->document->sha256 !== $selected->sha256_snapshot || $selected->document->size !== $selected->size_snapshot) {
                    throw new FileSearchCoordinationException('trial_binding');
                }
            }
            $preparation = RunFileSearch::query()->find($run->id);
            if ($preparation !== null && ($preparation->getAttribute('provider_project_key') !== $manifest['provider_project_key']
                || OperationalPolicy::validate($preparation->execution_policy_snapshot) !== $manifest['policy']
                || $preparation->getAttribute('requested_by_user_id') !== $manifest['owner_id']
                || OperationalPolicy::validate($preparation->providerControl?->policy_snapshot) !== $manifest['policy']
                || $preparation->getAttribute('requested_at')->lt($issued))) {
                throw new FileSearchCoordinationException('trial_binding');
            }
        } catch (Throwable) {
            throw new FileSearchCoordinationException('trial_binding');
        }
    }

    private function budget(string $kind): int
    {
        return $this->integrated() ? $this->manifest['budgets'][$kind]
            : ['preparation' => 86, 'science' => 0, 'cleanup' => 40, 'total' => 126][$kind];
    }

    /** The signed contract authorizes operations, never an arbitrary client configuration.
     * @param  array<string,mixed>  $manifest
     */
    private function validateIntegrated(array $manifest): void
    {
        $keys = ['simulation_only', 'run_id', 'project_id', 'owner_id', 'operator', 'provider_project_key', 'input_fingerprint',
            'profile', 'policy', 'documents', 'issued_at', 'expires_at', 'version', 'scientific_profile', 'budgets', 'windows', 'operations', 'local_input'];
        if (array_keys($manifest) !== $keys || $manifest['version'] !== 2
            || $manifest['operations'] !== ['prepare', 'F2.4', 'P1', 'P2', 'P3', 'P4', 'P5', 'P6', 'cleanup']
            || array_keys($manifest['budgets']) !== ['preparation', 'science', 'cleanup', 'total']
            || array_keys($manifest['windows']) !== ['preparation', 'science', 'cleanup']
            || array_keys($manifest['local_input']) !== ['bytes_per_request', 'estimated_tokens_per_request']) {
            throw new FileSearchCoordinationException('trial_integrated_contract');
        }
        foreach ([$manifest['budgets'], $manifest['windows'], $manifest['local_input']] as $values) {
            foreach ($values as $value) {
                if (! is_int($value) || $value < 1 || $value > 15000 * 1024) {
                    throw new FileSearchCoordinationException('trial_integrated_contract');
                }
            }
        }
        $profile = $manifest['scientific_profile'];
        ScientificProfile::assertCompatible($profile);
        if (! ScientificProfile::provider($profile) || $profile['authorization_ref'] !== null
            || $profile['documents'] !== count($manifest['documents'])
            || $profile['transport'] !== (app()->environment('testing') ? 'http_fake' : 'live')
            || $manifest['budgets']['science'] < $profile['limits']['requests']
            || $manifest['budgets']['preparation'] !== $manifest['policy']['max_requests_per_preparation']
            || $manifest['budgets']['cleanup'] !== $manifest['policy']['cleanup_request_reserve']
            || $manifest['budgets']['total'] !== array_sum(array_diff_key($manifest['budgets'], ['total' => true]))
            || $manifest['policy']['max_requests_per_window'] !== $manifest['budgets']['preparation'] + $manifest['budgets']['cleanup']
            || $manifest['policy']['request_window_seconds'] !== array_sum($manifest['windows'])
            || $manifest['windows']['preparation'] !== $manifest['policy']['preparation_window_seconds']
            || $manifest['windows']['science'] !== $profile['limits']['deadline_seconds']
            || $manifest['windows']['cleanup'] < $manifest['budgets']['cleanup'] * (self::logicalSeconds() + 20) + 120
            || array_sum($manifest['windows']) > 15000
            || $manifest['local_input']['bytes_per_request'] > $profile['limits']['request_bytes']
            || $manifest['local_input']['estimated_tokens_per_request'] > 125000
            || $manifest['policy']['min_request_interval_seconds'] !== 20 || $manifest['policy']['max_concurrent_requests'] !== 1) {
            throw new FileSearchCoordinationException('trial_integrated_contract');
        }
    }

    /** Already frozen provider profile plus the exact signed envelope identity.
     * @return array<string,mixed>
     */
    public function scientificProfile(): array
    {
        if (! $this->integrated()) {
            throw new FileSearchCoordinationException('trial_science_not_authorized');
        }
        $this->identity($this->runId());

        return [...$this->manifest['scientific_profile'], 'authorization_ref' => $this->authorization->hash()];
    }

    /** Identity/publication fence; no remote operation and no budget renewal.
     * @param  array<string,mixed>  $snapshot
     */
    public function assertScience(array $snapshot, bool $publication = false): void
    {
        if (! $this->integrated()) {
            throw new FileSearchCoordinationException('trial_science_not_authorized');
        }
        $runId = $this->runId();
        $expected = [...$this->manifest['scientific_profile'], 'authorization_ref' => $this->authorization->hash()];
        foreach (['input_fingerprint', 'provider_project_key'] as $binding) {
            if (array_key_exists($binding, $snapshot) && $snapshot[$binding] !== $this->manifest[$binding]) {
                throw new FileSearchCoordinationException('trial_scientific_binding');
            }
        }
        unset($snapshot['input_fingerprint'], $snapshot['provider_project_key']);
        if ($snapshot !== $expected) {
            throw new FileSearchCoordinationException('trial_scientific_binding');
        }
        $phase = $this->inspect($runId);
        if ($publication && $this->now()->gte(CarbonImmutable::parse($this->manifest['expires_at'])->subSeconds($this->manifest['windows']['cleanup']))) {
            throw new FileSearchCoordinationException('trial_science_window');
        }
        if (! in_array($phase, $publication ? ['science'] : ['preparation', 'science'], true)) {
            throw new FileSearchCoordinationException('trial_cleanup_only');
        }
    }

    /** Verify A against the current canonical C6 associations before granting science. */
    public function enterScience(int $runId): void
    {
        $this->assertScience($this->scientificProfile());
        app(FileSearchTrialEvidence::class)->assertCutA($runId);
        app(ScientificProcessing::class)->assertReady(RunFileSearch::query()->findOrFail($runId));
        $this->state(function (array &$state): void {
            if (! in_array($state['phase'], ['preparation', 'science'], true)
                || ($state['phase'] === 'preparation' && $this->now()->gte(CarbonImmutable::parse($this->manifest['expires_at'])->subSeconds($this->manifest['windows']['cleanup'] + $this->manifest['windows']['science'])))) {
                throw new FileSearchCoordinationException('trial_science_window');
            }
            $state['phase'] = 'science';
        });
    }

    /** Durable eligibility; callers dispatch a delayed job instead of blocking a worker. */
    public function scientificDue(int $runId): CarbonImmutable
    {
        $this->identity($runId);

        $due = $this->state(fn (array &$state) => $state['last_end'] === null ? $this->now()
            : $this->now()->max(CarbonImmutable::parse($state['last_end'])->addSeconds(20)));
        $providerDue = RunFileSearch::query()->findOrFail($runId)->providerControl?->getAttribute('next_request_at');

        return $providerDue === null ? $due : $due->max($providerDue);
    }

    public function scientificEligible(int $runId): bool
    {
        // Compare with the same authoritative clock used to compute eligibility.
        return $this->scientificDue($runId)->lte($this->now());
    }

    /** Called after the DB sending barrier, before credentials/HTTP, under physical exclusion.
     * @param  array<string,mixed>  $request
     */
    public function consumeScience(ScientificContext $claim, array $request): void
    {
        $this->assertScience($claim->snapshot(), publication: true);
        app(FileSearchProviderLock::class)->assertCurrentProcess($this->manifest['provider_project_key']);
        $processing = RunScientificProcessing::query()->findOrFail($claim->runId);
        $stage = RunStage::query()->findOrFail($claim->stageId);
        $hash = hash('sha256', json_encode($request, JSON_THROW_ON_ERROR));
        if ($claim->runId !== $this->runId() || $stage->run_id !== $claim->runId || $stage->state !== 'sending'
            || $stage->request_sha256 !== $hash || $processing->generation !== $claim->generation
            || $processing->lease_token !== $claim->token || $processing->lease_expires_at?->lte($this->now()) !== false
            || ! in_array($stage->stage, $this->manifest['operations'], true)
            || (isset($request['tools']) && $request['tools'][0]['file_search_store_names'] !== [RunFileSearch::query()->findOrFail($claim->runId)->remote_store_name])) {
            throw new FileSearchCoordinationException('trial_scientific_binding');
        }
        if ($this->scientificDue($claim->runId)->gt($this->now())) {
            throw new FileSearchCoordinationException('trial_budget_or_pacing');
        }
        $volume = self::inputVolume($request);
        if ($volume['local_bytes'] > $this->manifest['local_input']['bytes_per_request']
            || $volume['estimated_local_tokens'] > $this->manifest['local_input']['estimated_tokens_per_request']) {
            throw new FileSearchCoordinationException('trial_local_input_limit');
        }
        $this->assertScienceTime($processing);
        $this->state(function (array &$state) use ($claim, $hash): void {
            if ($state['phase'] !== 'science' || $this->now()->gte(CarbonImmutable::parse($this->manifest['expires_at']))
                || isset($state['used']['science:'.$claim->stageId]) || count($state['used']) >= $this->budget('total')
                || count(array_filter($state['used'], 'is_array')) >= $this->budget('science')
                || ($state['last_end'] !== null && CarbonImmutable::parse($state['last_end'])->addSeconds(20)->gt($this->now()))) {
                throw new FileSearchCoordinationException('trial_budget_or_pacing');
            }
            $state['used']['science:'.$claim->stageId] = ['request_sha256' => $hash, 'generation' => $claim->generation,
                'lease_token' => $claim->token, 'operator' => $this->operator];
        });
    }

    public function assertScienceTime(RunScientificProcessing $processing): void
    {
        $now = $this->now();
        $end = CarbonImmutable::parse($this->manifest['expires_at'])->subSeconds($this->manifest['windows']['cleanup']);
        if ($processing->deadline_at !== null) {
            $end = $end->min($processing->deadline_at);
        }
        if ($now->addSeconds($processing->snapshot['limits']['job_seconds'])->gt($end)) {
            throw new FileSearchCoordinationException('trial_science_window');
        }
    }

    /** Local heuristic only. File Search context has no preflight token guarantee.
     * @param  array<string,mixed>  $request
     * @return array<string,mixed>
     */
    public static function inputVolume(array $request): array
    {
        $bytes = strlen(json_encode($request, JSON_THROW_ON_ERROR));

        return ['local_bytes' => $bytes, 'estimated_local_tokens' => (int) ceil($bytes / 3),
            'estimation' => 'utf8_json_bytes_divided_by_3', 'retrieved_context_tokens' => null,
            'total_input_tokens_before_send' => null, 'tpm_guaranteed' => false];
    }

    /** Explicit stop, separate from global revocation. Physical ownership proves no local HTTP is alive. */
    public function stopScience(int $runId): void
    {
        $this->identity($runId);
        if (! $this->integrated()) {
            $this->stopPreparation($runId);

            return;
        }
        app(FileSearchProviderLock::class)->exclusive($this->manifest['provider_project_key'], function () use ($runId): void {
            $this->inspect($runId);
            app(ScientificProcessing::class)->locked($runId, function ($run, $preparation, $processing): void {
                if ($processing !== null) {
                    if ($processing->lease_expires_at?->gt($this->now())) {
                        throw new FileSearchCoordinationException('trial_science_lease_alive');
                    }
                    if (! in_array($processing->status, ['completed', 'failed', 'cancelled', 'revoked'], true)) {
                        app(ScientificProcessing::class)->stopLocked($run, false);
                        if (in_array($run->status->value, ['queued', 'running', 'interrupted'], true)) {
                            $run->transitionTo(AnalysisRunStatus::Cancelled);
                            $run->save();
                        }
                    }
                    $processing->forceFill(['lease_token' => null, 'lease_expires_at' => null])->save();
                }
            });
            $this->stopPreparation($runId);
        });
    }

    private function now(): CarbonImmutable
    {
        return app(FileSearchDocumentClock::class)->now()->utc();
    }

    private function path(int $runId): string
    {
        return 'testing/file-search-trials/'.$runId.'.json';
    }

    /** The file is reread under exclusion; workers never cache revocation or counters.
     * @template T
     *
     * @param  Closure(array<string, mixed>&): T  $callback
     * @return T
     */
    private function state(Closure $callback): mixed
    {
        if ($this->authorization !== null) {
            if ($this->authorization->manifest() !== $this->manifest) {
                throw new FileSearchCoordinationException('trial_binding');
            }

            return $this->authorization->state($callback);
        }
        $handle = @fopen(Storage::disk('local')->path($this->path($this->runId())), 'r+b');
        if ($handle === false) {
            throw new FileSearchCoordinationException('trial_permission_required');
        }
        try {
            if (! flock($handle, LOCK_EX | LOCK_NB)) {
                throw new FileSearchCoordinationException('trial_storage_busy');
            }
            $state = json_decode(stream_get_contents($handle, 65537), true, 32, JSON_THROW_ON_ERROR);
            if (! is_array($state) || ! is_array($state['used'] ?? null)
                || ! in_array($state['phase'] ?? null, ['preparation', 'cleanup_only', 'revoked'], true)
                || ! hash_equals(self::fingerprint($this->manifest), self::fingerprint($state['manifest']))) {
                throw new FileSearchCoordinationException('trial_state_invalid');
            }
            $result = $callback($state);
            $bytes = json_encode($state, JSON_THROW_ON_ERROR);
            rewind($handle);
            if (! ftruncate($handle, 0) || fwrite($handle, $bytes) !== strlen($bytes) || ! fflush($handle)) {
                throw new FileSearchCoordinationException('trial_storage');
            }

            return $result;
        } catch (FileSearchCoordinationException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw new FileSearchCoordinationException('trial_state_invalid');
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
