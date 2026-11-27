<?php

use App\Services\Analysis\ScientificFailure;
use App\Services\Analysis\ScientificProfile;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

pest()->extend(TestCase::class);

test('scientific transport is fake only with no endpoint exemptions', function (string $case) {
    Http::fake();
    config(['file_search.allow_real' => false, 'gemini.allow_real' => false]);
    if ($case === 'production') {
        app()->instance('env', 'production');
    }
    if ($case === 'local') {
        app()->instance('env', 'local');
    }
    if ($case === 'file-search') {
        config(['file_search.allow_real' => true]);
    }
    if ($case === 'gemini') {
        config(['gemini.allow_real' => true]);
    }
    if ($case === 'stray') {
        Http::preventStrayRequests(false);
    }
    if ($case === 'exemption') {
        Http::allowStrayRequests(['https://generativelanguage.googleapis.com/*']);
    }
    try {
        expect(fn () => ScientificProfile::guard())->toThrow(ScientificFailure::class, 'simulation_required');
        Http::assertNothingSent();
    } finally {
        app()->instance('env', 'testing');
    }
})->with(['production', 'local', 'file-search', 'gemini', 'stray', 'exemption']);

test('variable scientific sizes retain the full pipeline budget formula', function (int $count) {
    $snapshot = ScientificProfile::snapshot('gemini-4-hydrogen', $count);
    expect($snapshot['documents'])->toBe($count)->and($snapshot['limits']['requests'])->toBe(2 * $count + 5)
        ->and($snapshot['limits']['output_tokens'])->toBe(10240 * $count + 73728);
})->with([5, 6, 7, 50]);

test('scientific admission rejects out of range selections', function (int $count) {
    expect(fn () => ScientificProfile::snapshot('gemini-4-hydrogen', $count))->toThrow(ScientificFailure::class);
})->with([4, 51]);

test('sensitive payloads including nested encoded inputs are rejected', function (string $payload) {
    expect(fn () => ScientificProfile::safe($payload))->toThrow(ScientificFailure::class, 'sensitive_payload_rejected');
})->with(['{"Authorization":"synthetic"}', '{"input":"{\"api_key\":\"synthetic\"}"}', 'Bearer synthetic-secret', '-----BEGIN PRIVATE KEY-----']);

test('snapshot fingerprint ignores object ordering and preserves list order', function () {
    expect(ScientificProfile::fingerprint(['b' => 2, 'a' => [1, 2]]))->toBe(ScientificProfile::fingerprint(['a' => [1, 2], 'b' => 2]))
        ->and(ScientificProfile::fingerprint(['a' => [1, 2]]))->not->toBe(ScientificProfile::fingerprint(['a' => [2, 1]]));
});

test('scientific compatibility rejects unsupported snapshot and phase schema versions without fallback', function (string $part) {
    $snapshot = ScientificProfile::snapshot('gemini-4-hydrogen', 5);
    ScientificProfile::assertCompatible($snapshot);
    if ($part === 'snapshot') {
        $snapshot['version'] = 99;
    } else {
        $snapshot['prompts'][$part]['schema_version'] = 99;
    }
    expect(fn () => ScientificProfile::assertCompatible($snapshot))->toThrow(ScientificFailure::class, 'incompatible_tail_snapshot');
})->with(['snapshot', 'F2.4', 'P1', 'P5', 'P6']);
