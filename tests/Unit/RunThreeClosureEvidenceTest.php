<?php

use App\Services\FileSearch\RunThreeClosureEvidence as E;

function threeRemoteSnapshot(): array
{
    $store = 'fileSearchStores/three';

    return ['store' => $store, 'documents' => [['name' => $store.'/documents/one', 'display_name' => 'soa-synthetic',
        'size_bytes' => 100, 'status' => 'active']]];
}

test('run3 projections retain only verified metadata and never provider messages headers or echoed credentials', function () {
    $s = threeRemoteSnapshot();
    $d = $s['documents'][0];
    $body = ['name' => $d['name'], 'displayName' => $d['display_name'], 'sizeBytes' => '100', 'mimeType' => 'application/pdf',
        'state' => 'STATE_ACTIVE', 'headers' => ['authorization' => 'Bearer SYNTHETIC-ONLY'], 'message' => 'secret=synthetic-only'];
    $safe = E::project($body, 200, 'GET', $d['name'], $s);
    expect($safe)->toBe(array_intersect_key($body, array_flip(['name', 'displayName', 'sizeBytes', 'mimeType', 'state'])))
        ->and(json_encode($safe))->not->toContain('SYNTHETIC', 'secret=', 'authorization');
    expect(E::project(['error' => ['code' => 404, 'status' => 'NOT_FOUND', 'message' => 'Bearer SYNTHETIC-ONLY']], 404, 'GET', $d['name'], $s))
        ->toBe(['error' => ['code' => 404, 'status' => 'NOT_FOUND']]);
});

test('run3 rejects foreign contradictory malformed paginated or nonactive metadata before any delete', function (string $fault) {
    $s = threeRemoteSnapshot();
    $d = $s['documents'][0];
    $body = ['name' => $d['name'], 'displayName' => $d['display_name'], 'sizeBytes' => '100', 'mimeType' => 'application/pdf', 'state' => 'STATE_ACTIVE'];
    match ($fault) {
        'foreign' => $body['name'] = 'fileSearchStores/foreign/documents/one',
        'display' => $body['displayName'] = 'another',
        'size' => $body['sizeBytes'] = '101',
        'mime' => $body['mimeType'] = 'text/plain',
        'parent' => $body['parent'] = 'fileSearchStores/foreign',
        'state' => $body['state'] = 'STATE_PENDING',
        'contradiction' => $body['error'] = ['code' => 403],
        'malformed' => $body = [],
        'deleted' => $s['documents'][0]['status'] = 'deleted',
    };
    expect(fn () => E::project($body, 200, 'GET', $d['name'], $s))->toThrow(RuntimeException::class);
})->with(['foreign', 'display', 'size', 'mime', 'parent', 'state', 'contradiction', 'malformed', 'deleted']);

test('run3 rejects paginated inventories duplicate identities and false absence', function () {
    $s = threeRemoteSnapshot();
    expect(fn () => E::project(['documents' => null], 200, 'LIST', $s['store'], $s))->toThrow(RuntimeException::class);
    $d = $s['documents'][0];
    $remote = ['name' => $d['name'], 'displayName' => $d['display_name'], 'sizeBytes' => '100', 'mimeType' => 'application/pdf', 'state' => 'STATE_ACTIVE'];
    expect(fn () => E::project(['documents' => [$remote, $remote]], 200, 'LIST', $s['store'], $s))->toThrow(RuntimeException::class);
    expect(fn () => E::project(['documents' => [], 'nextPageToken' => 'synthetic'], 200, 'LIST', $s['store'], $s))->toThrow(RuntimeException::class);
    expect(fn () => E::project(['error' => ['code' => 403, 'status' => 'PERMISSION_DENIED']], 404, 'GET', $s['store'], $s))->toThrow(RuntimeException::class);
});

test('run3 already absent store still requires each of seven exact document absences and never sends DELETE', function () {
    $snapshot = ['store' => 'fileSearchStores/three', 'documents' => []];
    foreach (range(1, 7) as $i) {
        $snapshot['documents'][] = ['name' => $snapshot['store'].'/documents/doc-'.$i];
    }
    $calls = [];
    E::walk($snapshot, function ($kind, $resource, $statuses) use (&$calls): array {
        $calls[] = [$kind, $resource];

        return ['status' => 404, 'body' => ['error' => ['code' => 404, 'status' => 'NOT_FOUND']]];
    });
    expect($calls)->toHaveCount(9)->and(array_unique(array_column($calls, 0)))->toBe(['GET'])
        ->and(array_column(array_slice($calls, 1, 7), 1))->toBe(array_column($snapshot['documents'], 'name'));
});
