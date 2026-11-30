<?php

namespace App\Services\FileSearch;

use App\Services\Operations\SupervisedTrialRuntime;
use Closure;
use Illuminate\Support\Facades\Http;
use Throwable;

/** Verifier only: the approval private key must never be available to this application. */
final class FileSearchTrialAuthorization
{
    // Host Linux conformance accredited on 2026-11-30. Final-release FPM approval is a separate closed opt-in.
    public const LINUX_OPERATIONALLY_APPROVED = true;

    private const AUTHORITY_SHA256 = 'fbe3e0798bfcd2a637d0306be83561f3ef8268ea8e051dcecbc8af021001c069';

    private const ROOT = '/etc/stateoftheart/file-search-trial';

    private function __construct(
        private readonly string $envelopePath,
        private readonly string $publicKey,
        private readonly string $expectedHash,
        private readonly string $journalPath,
        private readonly bool $testing,
    ) {}

    public static function loadReal(): self
    {
        self::assertRealEnvironment();
        // Paths and trust anchor are application code, never worker/job arguments.
        $key = file_get_contents(self::ROOT.'/authority.pub');
        if ($key === false || ! hash_equals(self::AUTHORITY_SHA256, hash('sha256', $key))) {
            throw new FileSearchCoordinationException('trial_authority');
        }
        $hash = file_get_contents(self::ROOT.'/approved.sha256');
        if ($hash === false || preg_match('/\A[0-9a-f]{64}\z/', trim($hash)) !== 1) {
            throw new FileSearchCoordinationException('trial_authority');
        }

        return new self(self::ROOT.'/approved.json', $key, trim($hash), self::ROOT.'/state.jsonl', false);
    }

    /** Fictitious trust root and purpose; this object can never authorize live transport. */
    public static function forTesting(string $envelopePath, string $publicKey, string $expectedHash, string $journalPath): self
    {
        self::assertTesting();

        return new self($envelopePath, $publicKey, $expectedHash, $journalPath, true);
    }

    public static function assertRealEnvironment(): void
    {
        if (! self::operationallyApproved()) {
            throw new FileSearchCoordinationException('trial_linux_not_approved');
        }
        if (PHP_OS_FAMILY !== 'Linux' || PHP_SAPI !== 'cli'
            || ! extension_loaded('pcntl') || ! extension_loaded('posix')
            || ! function_exists('pcntl_async_signals') || ! function_exists('posix_kill')
            || config('file_search.allow_real') !== true || app()->environment('testing')) {
            throw new FileSearchCoordinationException('trial_linux_not_approved');
        }
        app(SupervisedTrialRuntime::class)->assertActive();
    }

    public static function operationallyApproved(): bool
    {
        return self::LINUX_OPERATIONALLY_APPROVED;
    }

    public static function authoritySha256(): string
    {
        return self::AUTHORITY_SHA256;
    }

    private static function assertTesting(): void
    {
        if (! app()->environment('testing') || ! Http::preventingStrayRequests()
            || Http::createPendingRequest()->isAllowedRequestUrl('https://generativelanguage.googleapis.com/v1beta/fileSearchStores')) {
            throw new FileSearchCoordinationException('trial_fictitious_authority');
        }
    }

    /** @return array<string, mixed> */
    public function manifest(): array
    {
        $this->testing ? self::assertTesting() : self::assertRealEnvironment();
        try {
            $bytes = file_get_contents($this->envelopePath);
            if ($bytes === false || strlen($bytes) > 65536 || ! hash_equals($this->expectedHash, hash('sha256', $bytes))) {
                throw new FileSearchCoordinationException('trial_authorization_substituted');
            }
            $envelope = json_decode($bytes, true, 32, JSON_THROW_ON_ERROR);
            if (array_keys($envelope) !== ['purpose', 'manifest', 'signature']
                || $envelope['purpose'] !== ($this->testing ? 'file-search-fictitious-v1' : 'file-search-live-v1')
                || ! is_array($envelope['manifest']) || ($envelope['manifest']['simulation_only'] ?? null) !== false) {
                throw new FileSearchCoordinationException('trial_authorization_invalid');
            }
            $signature = base64_decode($envelope['signature'], true);
            $payload = json_encode(['purpose' => $envelope['purpose'], 'manifest' => $envelope['manifest']], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $key = openssl_pkey_get_public($this->publicKey);
            $details = $key === false ? false : openssl_pkey_get_details($key);
            if ($signature === false || $key === false || $details === false || $details['type'] !== OPENSSL_KEYTYPE_RSA || $details['bits'] < 2048
                || openssl_verify($payload, $signature, $key, OPENSSL_ALGO_SHA256) !== 1) {
                throw new FileSearchCoordinationException('trial_authority');
            }

            return $envelope['manifest'];
        } catch (Throwable) {
            throw new FileSearchCoordinationException('trial_authorization_invalid');
        }
    }

    public function hash(): string
    {
        return $this->expectedHash;
    }

    public function purpose(): string
    {
        return $this->testing ? 'file-search-fictitious-v1' : 'file-search-live-v1';
    }

    public function assertOperator(string $operator): void
    {
        if (! $this->testing) {
            self::assertRealEnvironment();
            $identity = posix_getpwuid(posix_geteuid());
            if ($identity === false || $identity['name'] !== $operator) {
                throw new FileSearchCoordinationException('trial_effective_operator');
            }
        }
    }

    /** Replay a precreated append-only ledger. Never initialize or replace lost state.
     * Production requires root-owned parent and inode, worker append access only,
     * enforced append-only filesystem attribute; flock alone does not prevent rollback.
     *
     * @template T
     *
     * @param  Closure(array<string, mixed>&): T  $callback
     * @return T
     */
    public function state(Closure $callback): mixed
    {
        $manifest = $this->manifest();
        $handle = is_file($this->journalPath) ? @fopen($this->journalPath, 'a+b') : false;
        if ($handle === false) {
            throw new FileSearchCoordinationException('trial_state_missing');
        }
        try {
            if (! flock($handle, LOCK_EX | LOCK_NB)) {
                throw new FileSearchCoordinationException('trial_storage_busy');
            }
            $state = null;
            $sequence = 0;
            rewind($handle);
            while (($line = fgets($handle, 65537)) !== false) {
                $row = json_decode($line, true, 32, JSON_THROW_ON_ERROR);
                if (! str_ends_with($line, "\n") || ! is_array($row) || array_keys($row) !== ['authorization', 'sequence', 'phase', 'used', 'last_end']
                    || $row['authorization'] !== $this->expectedHash || $row['sequence'] !== $sequence++) {
                    throw new FileSearchCoordinationException('trial_state_invalid');
                }
                $this->transition($state, $row);
                $state = $row;
            }
            if ($state === null) {
                throw new FileSearchCoordinationException('trial_state_missing');
            }
            $before = $state;
            $state['manifest'] = $manifest;
            $result = $callback($state);
            if ($state['manifest'] !== $manifest) {
                throw new FileSearchCoordinationException('trial_binding');
            }
            unset($state['manifest']);
            $state['sequence'] = $sequence;
            $this->transition($before, $state);
            $compare = $state;
            $compare['sequence'] = $before['sequence'];
            if ($compare !== $before) {
                $bytes = json_encode($state, JSON_THROW_ON_ERROR)."\n";
                fseek($handle, 0, SEEK_END);
                if (fwrite($handle, $bytes) !== strlen($bytes) || ! fflush($handle) || ! fsync($handle)) {
                    throw new FileSearchCoordinationException('trial_storage');
                }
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

    /** @param array<string, mixed>|null $before
     * @param  array<string, mixed>  $after
     */
    private function transition(?array $before, array $after): void
    {
        $manifest = $this->manifest();
        $integrated = ($manifest['version'] ?? null) === 2;
        $phases = $integrated ? ['preparation' => 0, 'science' => 1, 'cleanup_only' => 2, 'revoked' => 3]
            : ['preparation' => 0, 'cleanup_only' => 1, 'revoked' => 2];
        $budgets = $integrated ? $manifest['budgets'] : ['preparation' => 86, 'science' => 0, 'cleanup' => 40, 'total' => 126];
        if (array_keys($after) !== ['authorization', 'sequence', 'phase', 'used', 'last_end']
            || $after['authorization'] !== $this->expectedHash || ! is_int($after['sequence']) || $after['sequence'] < 0
            || ! isset($phases[$after['phase']]) || ! is_array($after['used'])
            || array_diff(array_filter($after['used'], 'is_string'), ['preparation', 'cleanup']) !== []
            || count($after['used']) > $budgets['total'] || count(array_filter($after['used'], fn ($v) => $v === 'preparation')) > $budgets['preparation']
            || count(array_filter($after['used'], 'is_array')) > $budgets['science']
            || count(array_filter($after['used'], fn ($v) => $v === 'cleanup')) > $budgets['cleanup']
            || ($after['last_end'] !== null && (! is_string($after['last_end']) || preg_match('/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{6}Z\z/', $after['last_end']) !== 1))) {
            throw new FileSearchCoordinationException('trial_state_invalid');
        }
        foreach (array_keys($after['used']) as $intent) {
            $value = $after['used'][$intent];
            if ($integrated && is_string($intent) && preg_match('/\Ascience:[1-9][0-9]*\z/', $intent) === 1) {
                if (! is_array($value) || array_keys($value) !== ['request_sha256', 'generation', 'lease_token', 'operator']
                    || ! is_string($value['request_sha256']) || preg_match('/\A[0-9a-f]{64}\z/', $value['request_sha256']) !== 1
                    || ! is_int($value['generation']) || $value['generation'] < 1 || ! is_string($value['lease_token'])
                    || $value['operator'] !== $manifest['operator']) {
                    throw new FileSearchCoordinationException('trial_state_invalid');
                }
            } elseif (! is_int($intent) || $intent < 1 || ! in_array($value, ['preparation', 'cleanup'], true)) {
                throw new FileSearchCoordinationException('trial_state_invalid');
            }
        }
        if ($before === null) {
            if ($after['phase'] !== 'preparation' || $after['used'] !== [] || $after['last_end'] !== null) {
                throw new FileSearchCoordinationException('trial_state_invalid');
            }
        } elseif ($phases[$after['phase']] < $phases[$before['phase']]
            || array_intersect_key($after['used'], $before['used']) !== $before['used']
            || ($before['last_end'] !== null && ($after['last_end'] === null || $after['last_end'] < $before['last_end']))) {
            throw new FileSearchCoordinationException('trial_state_rollback');
        }
    }
}
