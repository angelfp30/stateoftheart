<?php

namespace App\Services\Operations;

use App\Services\Analysis\ScientificProfile;
use App\Services\FileSearch\FileSearchTrialAuthorization;
use App\Services\FileSearch\OperationalPolicy;
use DateTimeImmutable;
use RuntimeException;

/** Offline validation/signature only. Never boots Laravel, loads credentials or authorizes transport. */
final class SupervisedTrialPacket
{
    /** @param array<mixed> $value */
    public static function json(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /** @return array<string,mixed> */
    public static function read(string $path): array
    {
        if (! is_file($path) || is_link($path) || filesize($path) > 262144) {
            throw new RuntimeException('packet_file');
        }
        $data = json_decode((string) @file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
        if (! is_array($data)) {
            throw new RuntimeException('packet_shape');
        }

        return $data;
    }

    /** @param array<string,mixed> $packet
     * @return array<string,mixed>
     */
    public static function validate(array $packet, DateTimeImmutable $now, bool $fixture, bool $allowExpired = false): array
    {
        self::need(array_keys($packet) === ['format', 'release_sha', 'created_at', 'input', 'manifest'], 'packet_shape');
        self::need($packet['format'] === 'supervised-trial-packet-v1' && self::hash($packet['release_sha'], 40), 'packet_release');
        $m = $packet['manifest'];
        self::need(is_array($m) && array_keys($m) === ['simulation_only', 'run_id', 'project_id', 'owner_id', 'operator',
            'provider_project_key', 'input_fingerprint', 'profile', 'policy', 'documents', 'issued_at', 'expires_at',
            'version', 'scientific_profile', 'budgets', 'windows', 'operations', 'local_input'], 'manifest_shape');
        foreach (['run_id', 'project_id', 'owner_id'] as $key) {
            self::need(is_int($m[$key]) && $m[$key] > 0, 'manifest_identity');
        }
        self::need($m['simulation_only'] === false && $m['version'] === 2
            && is_string($m['operator']) && preg_match('/\A[a-z_][a-z0-9_-]{0,31}\z/', $m['operator']) === 1, 'manifest_identity');
        self::need($m['operations'] === ['prepare', 'F2.4', 'P1', 'P2', 'P3', 'P4', 'P5', 'P6', 'cleanup'], 'manifest_operations');
        $input = $packet['input'];
        self::need(is_array($input) && array_keys($input) === ['fingerprint_version', 'project_id', 'topic', 'configuration', 'documents']
            && $input['fingerprint_version'] === 1 && $input['project_id'] === $m['project_id']
            && is_string($input['topic']) && trim($input['topic']) !== '', 'packet_input');
        $fingerprint = hash('sha256', json_encode($input, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        self::need(self::hash($m['input_fingerprint']) && hash_equals($fingerprint, $m['input_fingerprint']), 'packet_fingerprint');
        $profile = ['version' => 1, 'api_version' => 'v1beta', 'embedding_model' => 'models/gemini-embedding-2',
            'chunking' => 'provider_default', 'limits' => ['connect_timeout_seconds' => 5,
                'request_timeout_seconds' => 15, 'max_response_bytes' => 2097152]];
        self::need($m['profile'] === $profile && $input['configuration'] === [
            'schema_version' => 2, 'provider' => 'gemini', 'capability_status' => 'candidate', 'model_id' => null,
            'processing_enabled' => false, 'store_strategy' => 'per_run', 'indexing_enabled' => true, 'indexing_profile' => $profile], 'packet_configuration');
        self::need(is_array($m['documents']) && array_is_list($m['documents']) && count($m['documents']) >= 5
            && count($m['documents']) <= 50 && is_array($input['documents']) && array_is_list($input['documents'])
            && count($input['documents']) === count($m['documents']), 'packet_documents');
        $ids = $originals = [];
        $bytes = 0;
        foreach ($m['documents'] as $i => $document) {
            $d = $input['documents'][$i];
            self::need(array_keys($document) === ['id', 'document_id', 'position', 'size_snapshot', 'sha256_snapshot']
                && is_int($document['id']) && $document['id'] > 0 && is_int($document['document_id']) && $document['document_id'] > 0
                && $document['position'] === $i + 1 && is_int($document['size_snapshot']) && $document['size_snapshot'] > 0
                && self::hash($document['sha256_snapshot']) && ! isset($ids[$document['id']]) && ! isset($originals[$document['document_id']]), 'packet_documents');
            self::need(array_keys($d) === ['project_id', 'document_id', 'sha256_snapshot', 'original_name_snapshot', 'size_snapshot', 'mime_snapshot', 'position']
                && $d['project_id'] === $m['project_id'] && $d['document_id'] === $document['document_id']
                && $d['sha256_snapshot'] === $document['sha256_snapshot'] && $d['size_snapshot'] === $document['size_snapshot']
                && $d['position'] === $i + 1 && $d['mime_snapshot'] === 'application/pdf' && is_string($d['original_name_snapshot']), 'packet_documents');
            $bytes += $document['size_snapshot'];
            $ids[$document['id']] = $originals[$document['document_id']] = true;
        }
        $policy = OperationalPolicy::configured($m['provider_project_key'], $m['policy']);
        self::need($bytes <= $policy['max_input_bytes'] && $policy['min_request_interval_seconds'] === 20, 'packet_volume');
        $n = count($m['documents']);
        self::need($m['scientific_profile'] === ScientificProfile::providerSnapshot($n, $fixture ? 'http_fake' : 'live'), 'packet_scientific_profile');
        self::need(array_keys($m['budgets']) === ['preparation', 'science', 'cleanup', 'total']
            && array_keys($m['windows']) === ['preparation', 'science', 'cleanup']
            && array_keys($m['local_input']) === ['bytes_per_request', 'estimated_tokens_per_request'], 'packet_limits');
        foreach ([$m['budgets'], $m['windows'], $m['local_input']] as $limits) {
            foreach ($limits as $limit) {
                self::need(is_int($limit) && $limit > 0 && $limit <= 15000 * 1024, 'packet_limits');
            }
        }
        self::need($m['budgets'] === ['preparation' => $policy['max_requests_per_preparation'], 'science' => 2 * $n + 5,
            'cleanup' => $policy['cleanup_request_reserve'], 'total' => $policy['max_requests_per_preparation'] + 2 * $n + 5 + $policy['cleanup_request_reserve']]
            && $policy['max_requests_per_window'] === $m['budgets']['preparation'] + $m['budgets']['cleanup']
            && $m['budgets']['preparation'] >= 1 + 3 * $n + 1 + $policy['max_pages_per_verification'] + 4
            && $m['budgets']['cleanup'] >= 3 * $n + 3 + $policy['max_pages_per_verification'], 'packet_budgets');
        self::need($m['windows']['preparation'] === 7200 && $m['windows']['science'] === 3600
            && $m['windows']['cleanup'] >= $m['budgets']['cleanup'] * 100 + 120
            && array_sum($m['windows']) <= 15000 && $policy['request_window_seconds'] === array_sum($m['windows'])
            && $policy['preparation_window_seconds'] === 7200 && $m['local_input']['bytes_per_request'] <= 375000
            && $m['local_input']['estimated_tokens_per_request'] <= 125000, 'packet_windows');
        $created = self::date($packet['created_at']);
        $issued = self::date($m['issued_at']);
        $expires = self::date($m['expires_at']);
        self::need($issued >= $created && $issued <= $created->modify('+5 minutes')
            && $issued <= $now && ($allowExpired || $expires > $now) && (float) $expires->format('U.u') - (float) $issued->format('U.u') === (float) array_sum($m['windows']), 'packet_time');

        return ['run' => $m['run_id'], 'input_sha256' => $m['input_fingerprint'], 'release_sha' => $packet['release_sha'],
            'documents' => $n, 'corpus_bytes' => $bytes, 'budgets' => $m['budgets'], 'expires_at' => $m['expires_at'],
            'preparation_minimum' => 3 * $n + 3, 'preparation_twelve_reads_each_plus_C6_margin' => 1 + 14 * $n + 1 + $policy['max_pages_per_verification'] + 4,
            'cleanup_minimum' => 3 * $n + 4, 'fixture' => $fixture];
    }

    /** @param array<string,mixed> $packet
     * @return array<string,mixed>
     */
    public static function sign(array $packet, #[\SensitiveParameter] string $privatePem, #[\SensitiveParameter] string $password, string $publicPem, string $approval, bool $fixture): array
    {
        $summary = self::validate($packet, new DateTimeImmutable('now'), $fixture);
        self::need($fixture || (FileSearchTrialAuthorization::operationallyApproved()
            && hash_equals(FileSearchTrialAuthorization::authoritySha256(), hash('sha256', $publicPem))), 'live_authority_not_approved');
        self::need($approval === 'APROBAR '.$summary['run'].' '.hash('sha256', self::json($packet)), 'individual_approval_required');
        self::need(str_contains($privatePem, '-----BEGIN ENCRYPTED PRIVATE KEY-----') && $password !== '', 'encrypted_private_key_required');
        $key = @openssl_pkey_get_private($privatePem, $password);
        self::need($key !== false && (openssl_pkey_get_details($key)['type'] ?? null) === OPENSSL_KEYTYPE_RSA
            && (openssl_pkey_get_details($key)['bits'] ?? 0) >= 2048, 'private_key');
        $payload = ['purpose' => $fixture ? 'file-search-fictitious-v1' : 'file-search-live-v1', 'manifest' => $packet['manifest']];
        self::need(openssl_sign(self::json($payload), $signature, $key, OPENSSL_ALGO_SHA256), 'signature_failed');
        $envelope = [...$payload, 'signature' => base64_encode($signature)];
        self::verify($packet, $envelope, $publicPem, hash('sha256', $publicPem));

        return $envelope;
    }

    /** @param array<string,mixed> $packet
     * @param  array<string,mixed>  $envelope
     * @return array<string,mixed>
     */
    public static function verify(array $packet, array $envelope, string $publicPem, string $pin, bool $allowExpired = false): array
    {
        self::need(array_keys($envelope) === ['purpose', 'manifest', 'signature']
            && in_array($envelope['purpose'], ['file-search-live-v1', 'file-search-fictitious-v1'], true)
            && $envelope['manifest'] === $packet['manifest'] && self::hash($pin) && hash_equals($pin, hash('sha256', $publicPem)), 'envelope_binding');
        $fixture = $envelope['purpose'] === 'file-search-fictitious-v1';
        $summary = self::validate($packet, new DateTimeImmutable('now'), $fixture, $allowExpired);
        $key = openssl_pkey_get_public($publicPem);
        $signature = base64_decode($envelope['signature'], true);
        self::need($key !== false && (openssl_pkey_get_details($key)['type'] ?? null) === OPENSSL_KEYTYPE_RSA
            && (openssl_pkey_get_details($key)['bits'] ?? 0) >= 2048 && $signature !== false
            && strlen(self::json($envelope)) <= 65536
            && openssl_verify(self::json(['purpose' => $envelope['purpose'], 'manifest' => $envelope['manifest']]), $signature, $key, OPENSSL_ALGO_SHA256) === 1, 'envelope_signature');

        return $summary;
    }

    public static function exclusive(string $path, string $bytes): void
    {
        $previous = umask(0077);
        try {
            $stream = @fopen($path, 'x+b');
            self::need($stream !== false, 'output_exists_or_unavailable');
            try {
                self::need(fwrite($stream, $bytes) === strlen($bytes) && fflush($stream) && fsync($stream), 'output_write');
            } finally {
                fclose($stream);
            }
        } finally {
            umask($previous);
        }
    }

    private static function date(mixed $value): DateTimeImmutable
    {
        self::need(is_string($value) && preg_match('/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{6}Z\z/', $value) === 1, 'packet_time');
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s.u\Z', $value, new \DateTimeZone('UTC'));
        self::need($date !== false && $date->format('Y-m-d\TH:i:s.u\Z') === $value, 'packet_time');

        return $date;
    }

    private static function hash(mixed $value, int $length = 64): bool
    {
        return is_string($value) && preg_match('/\A[0-9a-f]{'.$length.'}\z/', $value) === 1;
    }

    /** @phpstan-assert true $condition */
    private static function need(bool $condition, string $reason): void
    {
        if (! $condition) {
            throw new RuntimeException($reason);
        }
    }
}
