<?php

namespace Tests\Support;

use App\Services\FileSearch\FileSearchTrialAuthorization;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/** Offline fixture only. Its purpose and trust root cannot authorize live HTTP. */
final class FileSearchSignedFixture
{
    /**
     * @param  array<string, mixed>  $manifest
     * @return array{FileSearchTrialAuthorization, string, string, string}
     */
    public static function issue(array $manifest): array
    {
        $disk = Storage::disk('local');
        $disk->makeDirectory('testing/signed');
        $prefix = $disk->path('testing/signed/'.Str::uuid());
        file_put_contents($prefix.'.cnf', "[req]\ndistinguished_name=dn\n[dn]\n");
        $private = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048, 'config' => $prefix.'.cnf']);
        if ($private === false || ($details = openssl_pkey_get_details($private)) === false) {
            throw new RuntimeException('Fictitious signing fixture failed.');
        }
        $public = $details['key'];
        $manifest['simulation_only'] = false;
        $payload = ['purpose' => 'file-search-fictitious-v1', 'manifest' => $manifest];
        if (! openssl_sign(json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), $signature, $private, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Fictitious signing fixture failed.');
        }
        $bytes = json_encode([...$payload, 'signature' => base64_encode($signature)], JSON_THROW_ON_ERROR);
        $hash = hash('sha256', $bytes);
        $handle = fopen($prefix.'.json', 'x+b');
        fwrite($handle, $bytes);
        fclose($handle);
        file_put_contents($prefix.'.jsonl', json_encode(['authorization' => $hash, 'sequence' => 0, 'phase' => 'preparation', 'used' => [], 'last_end' => null])."\n");
        config(['file_search.allow_real' => false, 'file_search.simulate_trial' => false, 'file_search.simulate_store_creation' => false,
            'file_search.simulate_document_preparation' => false, 'file_search.simulate_inventory_verification' => false,
            'file_search.simulate_cleanup' => false]);

        return [FileSearchTrialAuthorization::forTesting($prefix.'.json', $public, $hash, $prefix.'.jsonl'), $prefix, $public, $hash];
    }
}
