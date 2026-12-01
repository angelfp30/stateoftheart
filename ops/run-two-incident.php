<?php

// Offline run 2 helper only: no Laravel bootstrap, credentials, HTTP or database.
require dirname(__DIR__).'/vendor/autoload.php';

use App\Services\FileSearch\ResourceNames;

try {
    $mode = $argv[1] ?? '';
    $directory = realpath($argv[2] ?? '');
    if ($directory === false || ! is_dir($directory) || ! in_array($mode, ['store', 'identify', 'verify-document', 'verify-absence', 'receipt'], true)) {
        throw new RuntimeException;
    }
    $load = static function (string $name) use ($directory): array {
        $path = $directory.'/'.$name;
        if (! is_file($path) || is_link($path) || filesize($path) > 1048576) {
            throw new RuntimeException;
        }
        $bytes = file_get_contents($path);
        if ($bytes === false) {
            throw new RuntimeException;
        }
        $value = json_decode($bytes, true, 32, JSON_THROW_ON_ERROR);
        if (! is_array($value)) {
            throw new RuntimeException;
        }

        return $value;
    };
    $inspect = $load('inspect.json');
    $store = $inspect['store'] ?? null;
    if (($inspect['run'] ?? null) !== 2 || ($inspect['operation_rows'] ?? null) !== 9 || ($inspect['preparation'] ?? null) !== 'needs_review'
        || ($inspect['first_document']['id'] ?? null) !== 8 || ! ResourceNames::store($store)) {
        throw new RuntimeException;
    }
    if ($mode === 'store') {
        echo $store, PHP_EOL;
        exit(0);
    }
    if (($load('evidence-0.json')['name'] ?? null) !== $store) {
        throw new RuntimeException;
    }
    $inventory = $load('evidence-1.json');
    if (($inventory['nextPageToken'] ?? '') !== '' || ! is_array($inventory['documents'] ?? null)
        || count($inventory['documents']) !== 1) {
        throw new RuntimeException;
    }
    $document = $inventory['documents'][0]['name'] ?? null;
    $identity = static function (array $body) use ($inspect, $store, $document): void {
        if (! ResourceNames::document($document, $store) || ($body['name'] ?? null) !== $document
            || ($body['displayName'] ?? null) !== ($inspect['display_name'] ?? null)
            || (string) ($body['sizeBytes'] ?? '') !== (string) $inspect['first_document']['size_snapshot']
            || ($body['mimeType'] ?? null) !== 'application/pdf'
            || ! in_array($body['state'] ?? null, ['STATE_UNSPECIFIED', 'STATE_PENDING', 'STATE_ACTIVE', 'STATE_FAILED'], true)) {
            throw new RuntimeException;
        }
    };
    $identity($inventory['documents'][0]);
    if ($mode === 'identify') {
        echo $document, PHP_EOL;
        exit(0);
    }
    $remote = $load('evidence-2.json');
    $identity($remote);
    // Discovery permits a diagnostic GET; deletion keeps the original ACTIVE barrier.
    if ($inventory['documents'][0]['state'] !== 'STATE_ACTIVE' || $remote['state'] !== 'STATE_ACTIVE') {
        throw new RuntimeException;
    }
    if ($mode === 'verify-document') {
        echo 'document_identity_verified state='.$remote['state'], PHP_EOL;
        exit(0);
    }
    $absence = $load('evidence-4.json');
    $empty = $load('evidence-5.json');
    $emptyDocuments = array_key_exists('documents', $empty) ? $empty['documents'] : [];
    if (($absence['error']['code'] ?? null) !== 404 || ($absence['error']['status'] ?? null) !== 'NOT_FOUND'
        || $emptyDocuments !== [] || ($empty['nextPageToken'] ?? '') !== '') {
        throw new RuntimeException;
    }
    if ($mode === 'verify-absence') {
        echo 'document_absence_and_empty_inventory_verified', PHP_EOL;
        exit(0);
    }
    $actor = $argv[3] ?? '';
    if (! preg_match('/\A[a-z_][a-z0-9_-]{0,31}\z/', $actor)) {
        throw new RuntimeException;
    }
    $receipt = ['version' => 1, 'run' => 2, 'provider_project_key' => $inspect['provider_project_key'], 'store' => $store,
        'document' => $document, 'display_name' => $inspect['display_name'], 'size_bytes' => $inspect['first_document']['size_snapshot'],
        'mime_type' => 'application/pdf', 'actor' => $actor,
        'authorization_sha256' => hash_file('sha256', $directory.'/approved.json'),
        'journal_sha256' => hash_file('sha256', $directory.'/state.jsonl'), 'operations_sha256' => $inspect['operations_sha256']];
    $steps = [['GET', $store, 200], ['LIST', $store, 200], ['GET', $document, 200], ['DELETE', $document, 200],
        ['GET', $document, 404], ['LIST', $store, 200], ['DELETE', $store, 200], ['GET', $store, 404]];
    $last = null;
    foreach ($steps as $index => [$method, $resource, $status]) {
        $http = $load('http-'.$index.'.json');
        $at = new DateTimeImmutable($http['at']);
        if (($http['status'] ?? null) !== $status || ($last !== null && $at < $last)) {
            throw new RuntimeException;
        }
        $last = $at;
        $body = $load('evidence-'.$index.'.json');
        if (in_array($index, [3, 6], true) && $body !== []) {
            throw new RuntimeException;
        }
        if ($index === 7 && (($body['error']['code'] ?? null) !== 404 || ($body['error']['status'] ?? null) !== 'NOT_FOUND')) {
            throw new RuntimeException;
        }
        $receipt['steps'][] = ['method' => $method, 'resource' => $resource, 'status' => $status, 'at' => $http['at'],
            'evidence_sha256' => hash_file('sha256', $directory.'/evidence-'.$index.'.json'),
            'documents' => $index === 1 ? [$document] : [], 'next_page_token' => null, 'force' => false];
    }
    $bytes = json_encode($receipt, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    $output = @fopen($directory.'/closure.json', 'xb');
    if ($output === false || fwrite($output, $bytes) !== strlen($bytes) || ! fflush($output) || ! fsync($output)) {
        throw new RuntimeException;
    }
    fclose($output);
    echo hash('sha256', $bytes), PHP_EOL;
} catch (Throwable) {
    fwrite(STDERR, "run_two_offline_check_failed\n");
    exit(1);
}
