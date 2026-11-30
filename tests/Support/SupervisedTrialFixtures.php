<?php

namespace Tests\Support;

use App\Services\Analysis\AnalysisConfiguration;
use App\Services\Analysis\ScientificProfile;
use App\Services\FileSearch\OperationalPolicy;
use App\Services\Operations\SupervisedTrialPacket as Packet;
use DateTimeImmutable;
use RuntimeException;

final class SupervisedTrialFixtures
{
    public static function plan(int $bytes = 700): array
    {
        return ['operator' => 'stateoftheart-worker', 'provider_project_key' => 'projects/123456789012',
            'policy' => array_replace(OperationalPolicy::inventorySimulation(), [
                'min_request_interval_seconds' => 20, 'max_requests_per_window' => 126,
                'request_window_seconds' => 15000, 'document_window_seconds' => 600,
                'preparation_window_seconds' => 7200, 'cleanup_request_reserve' => 40, 'max_input_bytes' => $bytes]),
            'budgets' => ['preparation' => 86, 'science' => 19, 'cleanup' => 40, 'total' => 145],
            'windows' => ['preparation' => 7200, 'science' => 3600, 'cleanup' => 4200],
            'local_input' => ['bytes_per_request' => 375000, 'estimated_tokens_per_request' => 125000]];
    }

    public static function packet(): array
    {
        $plan = self::plan();
        $configuration = AnalysisConfiguration::defaults(2);
        $configuration['indexing_enabled'] = true;
        $configuration['indexing_profile']['limits']['connect_timeout_seconds'] = 5;
        $configuration['indexing_profile']['limits']['request_timeout_seconds'] = 15;
        $rows = $documents = [];
        for ($i = 1; $i <= 7; $i++) {
            $rows[] = ['project_id' => 2, 'document_id' => $i, 'sha256_snapshot' => hash('sha256', 'synthetic-'.$i),
                'original_name_snapshot' => 'synthetic-'.$i.'.pdf', 'size_snapshot' => 100, 'mime_snapshot' => 'application/pdf', 'position' => $i];
            $documents[] = ['id' => $i + 10, 'document_id' => $i, 'position' => $i, 'size_snapshot' => 100, 'sha256_snapshot' => hash('sha256', 'synthetic-'.$i)];
        }
        $input = ['fingerprint_version' => 1, 'project_id' => 2, 'topic' => 'Synthetic corpus', 'configuration' => $configuration, 'documents' => $rows];
        $issued = new DateTimeImmutable('-1 second', new \DateTimeZone('UTC'));
        $date = static fn (DateTimeImmutable $d) => $d->format('Y-m-d\TH:i:s.u\Z');

        return ['format' => 'supervised-trial-packet-v1', 'release_sha' => str_repeat('a', 40), 'created_at' => $date($issued->modify('-1 second')), 'input' => $input,
            'manifest' => ['simulation_only' => false, 'run_id' => 1, 'project_id' => 2, 'owner_id' => 3,
                'operator' => $plan['operator'], 'provider_project_key' => $plan['provider_project_key'],
                'input_fingerprint' => hash('sha256', json_encode($input, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)),
                'profile' => $configuration['indexing_profile'], 'policy' => $plan['policy'], 'documents' => $documents,
                'issued_at' => $date($issued), 'expires_at' => $date($issued->modify('+15000 seconds')), 'version' => 2,
                'scientific_profile' => ScientificProfile::providerSnapshot(7), 'budgets' => $plan['budgets'], 'windows' => $plan['windows'],
                'operations' => ['prepare', 'F2.4', 'P1', 'P2', 'P3', 'P4', 'P5', 'P6', 'cleanup'], 'local_input' => $plan['local_input']]];
    }

    /** Encrypted fictitious key in memory only; never a reusable real authority. */
    public static function keys(): array
    {
        static $keys;
        if ($keys !== null) {
            return $keys;
        }
        $config = tempnam(sys_get_temp_dir(), 'sota-fictitious-cnf-');
        try {
            file_put_contents($config, "[req]\ndistinguished_name=dn\n[dn]\n");
            $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048, 'config' => $config]);
            if ($key === false || ! openssl_pkey_export($key, $private, 'fictitious-passphrase', ['config' => $config])) {
                throw new RuntimeException('Fictitious key generation failed');
            }

            return $keys = [$private, openssl_pkey_get_details($key)['key'], 'fictitious-passphrase'];
        } finally {
            unlink($config);
        }
    }

    public static function approval(array $packet): string
    {
        return 'APROBAR '.$packet['manifest']['run_id'].' '.hash('sha256', Packet::json($packet));
    }
}
