<?php

use App\Services\Analysis\ScientificFailure;
use App\Services\Analysis\ScientificPayloadSafety;
use App\Services\Analysis\ScientificProfile;
use App\Services\Gemini\InteractionResponse;
use App\Services\Gemini\ScientificClient;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Support\ScientificFixtures;
use Tests\TestCase;

pest()->extend(TestCase::class);

function opaqueInteraction(): array
{
    return ['id' => 'synthetic_interaction', 'model' => 'gemini-3.5-flash-lite', 'status' => 'completed',
        'steps' => [['type' => 'thought', 'signature' => ScientificFixtures::opaqueSignature()],
            ['type' => 'file_search_call', 'id' => 'synthetic_call', 'signature' => ScientificFixtures::opaqueSignature()],
            ['type' => 'file_search_result', 'call_id' => 'synthetic_call', 'signature' => ScientificFixtures::opaqueSignature()],
            ['type' => 'model_output', 'content' => [['type' => 'text', 'text' => '{"facts":[]}']]]]];
}

function checkOpaque(array $body, bool $retrieval = true): void
{
    ScientificPayloadSafety::check(json_encode($body, JSON_THROW_ON_ERROR), 'http_response', 200, 3, 39,
        ScientificProfile::providerSnapshot(7), $retrieval);
}

test('long canonical signatures reproduce the old syntax collision but pass only typed response scanning', function () {
    $signature = ScientificFixtures::opaqueSignature();
    expect(strlen($signature))->toBe(65536)->and(base64_encode(base64_decode($signature, true)))->toBe($signature);
    expect(fn () => ScientificProfile::safe($signature))->toThrow(ScientificFailure::class, 'sensitive_payload_rejected');
    $body = opaqueInteraction();
    checkOpaque($body);
    $decoded = InteractionResponse::decode(json_encode($body), [$body['model']], true);
    expect($decoded['steps'])->toHaveCount(3);
    foreach ($decoded['steps'] as $step) {
        expect($step)->not->toHaveKey('signature');
    }
    expect($body['steps'][0]['signature'])->toBe($signature); // Original bytes are not transformed.
});

test('all documented optional signature locations accept absence or null without promoting incomplete science', function (bool $absent) {
    $body = opaqueInteraction();
    foreach ([0, 1, 2] as $i) {
        if ($absent) {
            unset($body['steps'][$i]['signature']);
        } else {
            $body['steps'][$i]['signature'] = null;
        }
    }
    $body['steps'][0]['summary'] = null;
    $body['status'] = 'incomplete';
    checkOpaque($body);
    expect(InteractionResponse::decode(json_encode($body), [$body['model']], true)['status'])->toBe('incomplete');
})->with([false, true]);

test('malformed opaque signatures cannot acquire a valid provider envelope', function (mixed $value, int $index) {
    $body = opaqueInteraction();
    $body['steps'][$index]['signature'] = $value;
    expect(InteractionResponse::decode(json_encode($body), [$body['model']], true))->toBeNull();
})->with(['empty' => '', 'array' => [[]], 'object' => (object) ['data' => 'AA=='], 'integer' => 1,
    'boolean' => true, 'url-safe' => '_w==', 'whitespace' => "QQ==\n", 'padding' => 'QQ', 'pad-bits' => 'QR==', 'invalid' => 'not base64!'])
    ->with([0, 1, 2]);

test('opaque treatment never applies to other fields requests legacy profiles or malformed provenance', function (string $fault) {
    $body = opaqueInteraction();
    $profile = ScientificProfile::providerSnapshot(7);
    $retrieval = true;
    match ($fault) {
        'root' => $body['signature'] = ScientificFixtures::opaqueSignature(),
        'nested' => $body['steps'][2]['extra'] = ['signature' => ScientificFixtures::opaqueSignature()],
        'text' => $body['steps'][3]['content'][0]['text'] = ScientificFixtures::opaqueSignature(),
        'annotation' => $body['steps'][3]['content'][0]['annotations'] = [['type' => 'file_citation', 'signature' => ScientificFixtures::opaqueSignature()]],
        'json' => $body['steps'][3]['content'][0]['text'] = json_encode(['signature' => ScientificFixtures::opaqueSignature()]),
        'model' => $body['model'] = 'another-model',
        'id' => $body['id'] = '../foreign',
        'link' => $body['steps'][2]['call_id'] = 'foreign',
        'tool' => $body['steps'][2]['type'] = 'unknown_tool_result',
        'not-retrieval' => $retrieval = false,
        'request' => $profile = null,
        'legacy' => $profile = ScientificProfile::snapshot('gemini-4-hydrogen', 7),
    };
    expect(fn () => ScientificPayloadSafety::check(json_encode($body), 'http_response', 200, 3, 39, $profile, $retrieval))
        ->toThrow(ScientificFailure::class, 'sensitive_payload_rejected');
})->with(['root', 'nested', 'text', 'annotation', 'json', 'model', 'id', 'link', 'tool', 'not-retrieval', 'request', 'legacy']);

test('credentials remain rejected in protected fields and decoded opaque bytes', function (string $credential, string $where) {
    $body = opaqueInteraction();
    match ($where) {
        'text' => $body['steps'][3]['content'][0]['text'] = $credential,
        'summary' => $body['steps'][0]['summary'] = [['type' => 'text', 'text' => $credential]],
        'annotation' => $body['steps'][3]['content'][0]['annotations'] = [['type' => 'file_citation', 'source' => $credential]],
        'metadata' => $body['extra'] = ['nested' => ['headers' => ['value' => $credential]]],
        'encoded-json' => $body['steps'][3]['content'][0]['text'] = json_encode(['deep' => ['text' => $credential]]),
        'decoded-signature' => $body['steps'][0]['signature'] = base64_encode($credential),
    };
    expect(fn () => checkOpaque($body))->toThrow(ScientificFailure::class, 'sensitive_payload_rejected');
})->with(['Bearer SYNTHETIC-NOT-A-CREDENTIAL', 'AIza'.str_repeat('S', 35), '-----BEGIN PRIVATE KEY-----', '{"api_key":"synthetic-only"}', 'password=synthetic-only'])
    ->with(['text', 'summary', 'annotation', 'metadata', 'encoded-json', 'decoded-signature']);

test('canonical whole API key shaped strings do not acquire opaque semantics', function (string $signature) {
    $body = opaqueInteraction();
    $body['steps'][0]['signature'] = $signature;
    expect(base64_encode(base64_decode($body['steps'][0]['signature'], true)))->toBe($body['steps'][0]['signature']);
    expect(fn () => checkOpaque($body))->toThrow(ScientificFailure::class, 'sensitive_payload_rejected');
})->with(['un-padded' => 'AIza'.str_repeat('A', 36), 'padded' => 'AIza'.str_repeat('A', 35).'=']);

test('diagnostics contain only stable rules sanitized locations and original body identity in every phase', function (string $phase) {
    Log::spy();
    $bytes = json_encode(['UNTRUSTED-SYNTHETIC-NAME' => ['text' => json_encode(['headers' => ['Authorization' => 'Bearer SYNTHETIC-TOKEN']])]]);
    try {
        ScientificPayloadSafety::check($bytes, $phase, 200, 3, 39);
        test()->fail('Expected sensitive rejection');
    } catch (ScientificFailure $failure) {
        expect($failure->reason)->toBe('sensitive_payload_rejected')
            ->and($failure->diagnostic)->toBe(['rule' => 'key.headers', 'location' => '$.*.text.*', 'phase' => $phase,
                'http_status' => 200, 'body_bytes' => strlen($bytes), 'body_sha256' => hash('sha256', $bytes), 'run_id' => 3, 'stage_id' => 39]);
        Log::shouldHaveReceived('warning')->once()->with('scientific_payload_rejected', $failure->diagnostic);
        expect(json_encode($failure->diagnostic))->not->toContain('UNTRUSTED', 'SYNTHETIC-TOKEN', 'Authorization');
    }
})->with(['request_admission', 'request_transport', 'http_response', 'receipt_record', 'receipt_read', 'result_persistence']);

test('logging failure cannot admit rejected bytes', function () {
    Log::shouldReceive('warning')->once()->andThrow(new RuntimeException('synthetic logger unavailable'));
    expect(fn () => ScientificProfile::safe('Bearer SYNTHETIC-TOKEN'))->toThrow(ScientificFailure::class, 'sensitive_payload_rejected');
});

test('duplicate JSON keys cannot hide earlier credentials behind an opaque projection', function (string $key) {
    $body = json_encode(opaqueInteraction());
    $body = substr($body, 0, -1).',"'.$key.'":"Bearer SYNTHETIC-HIDDEN","'.$key.'":"clean"}';
    try {
        ScientificPayloadSafety::check($body, 'http_response', 200, 3, 39, ScientificProfile::providerSnapshot(7), true);
        test()->fail('Expected duplicate-key rejection');
    } catch (ScientificFailure $failure) {
        expect($failure->diagnostic['rule'])->toBe('json.duplicate_key');
    }
})->with(['text', 'signa\\u0074ure']);

test('the transport entry rejects credentials and signature collisions in requests before HTTP', function (bool $opaque) {
    Http::fake();
    Http::preventStrayRequests();
    config(['gemini.allow_real' => false, 'file_search.allow_real' => false]);
    $profile = ScientificProfile::providerSnapshot(7);
    $request = ['model' => $profile['model'], 'store' => false, 'background' => false,
        'input' => $opaque ? json_encode(['signature' => ScientificFixtures::opaqueSignature()]) : 'Bearer SYNTHETIC-ONLY',
        'generation_config' => [...$profile['generation'], 'max_output_tokens' => 2048]];
    expect(fn () => app(ScientificClient::class)->post($request, $profile))
        ->toThrow(ScientificFailure::class, 'sensitive_payload_rejected');
    Http::assertNothingSent();
})->with([false, true]);

test('response shaped values do not gain opaque semantics in request or result phases', function (string $phase) {
    expect(fn () => ScientificPayloadSafety::check(json_encode(opaqueInteraction()), $phase, null, 3, 39,
        ScientificProfile::providerSnapshot(7), true))->toThrow(ScientificFailure::class, 'sensitive_payload_rejected');
})->with(['request_admission', 'request_transport', 'result_persistence', 'payload']);

test('rejected request values are redacted from exception arguments as well as diagnostics', function () {
    Http::fake();
    Http::preventStrayRequests();
    config(['gemini.allow_real' => false, 'file_search.allow_real' => false]);
    $profile = ScientificProfile::providerSnapshot(7);
    $request = ['model' => $profile['model'], 'store' => false, 'background' => false,
        'input' => 'Bearer SYNTHETIC-TRACE-PAYLOAD-DO-NOT-LOG',
        'generation_config' => [...$profile['generation'], 'max_output_tokens' => 2048]];
    $previous = ini_set('zend.exception_ignore_args', '0');
    try {
        expect(ini_get('zend.exception_ignore_args'))->toBe('0');
        try {
            app(ScientificClient::class)->post($request, $profile);
            test()->fail('Expected rejected request');
        } catch (ScientificFailure $failure) {
            expect($failure->reason)->toBe('sensitive_payload_rejected')
                ->and(json_encode($failure->getTrace(), JSON_PARTIAL_OUTPUT_ON_ERROR))->not->toContain('SYNTHETIC-TRACE-PAYLOAD-DO-NOT-LOG')
                ->and(json_encode($failure->diagnostic))->not->toContain('SYNTHETIC-TRACE-PAYLOAD-DO-NOT-LOG');
        }
    } finally {
        ini_set('zend.exception_ignore_args', $previous);
    }
    Http::assertNothingSent();
});
