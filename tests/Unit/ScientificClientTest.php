<?php

use App\Services\Analysis\ScientificFailure;
use App\Services\Analysis\ScientificProfile;
use App\Services\Gemini\InteractionResponse;
use App\Services\Gemini\ScientificClient;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

pest()->extend(TestCase::class);

function syntheticInteraction(string $status = 'completed'): array
{
    return ['id' => 'synthetic_interaction', 'model' => 'gemini-3.5-flash-lite', 'status' => $status,
        'created' => '2026-11-28T12:00:00Z', 'updated' => '2026-11-28T12:00:00Z',
        'steps' => [['type' => 'thought', 'signature' => base64_encode('synthetic_signature'), 'summary' => [['type' => 'text', 'text' => 'not output']]],
            ['type' => 'model_output', 'content' => [['type' => 'text', 'text' => '[]']]]]];
}

test('provider profile freezes Flash Lite generation timing provenance and unchanged scientific budgets', function () {
    $profile = ScientificProfile::providerSnapshot(5);
    expect($profile)->toMatchArray(['version' => 2, 'model' => 'gemini-3.5-flash-lite', 'simulation_only' => true,
        'provenance' => 'provider_contract_http_fake', 'transport' => 'http_fake', 'api_version' => 'v1', 'authorization_ref' => null])
        ->and($profile['generation'])->toBe(['thinking_level' => 'low', 'thinking_summaries' => 'none'])
        ->and($profile['limits'])->toMatchArray(['connect_seconds' => 10, 'http_seconds' => 120, 'job_seconds' => 150,
            'lease_seconds' => 180, 'retry_after_seconds' => 210, 'deadline_seconds' => 3600, 'requests' => 15, 'output_tokens' => 124928])
        ->and(ScientificProfile::providerSnapshot(7)['limits'])->toMatchArray(['requests' => 19, 'output_tokens' => 145408]);
    config(['scientific.generation.thinking_level' => 'medium', 'scientific.timing.http_seconds' => 121]);
    expect($profile['generation']['thinking_level'])->toBe('low')->and($profile['limits']['http_seconds'])->toBe(120);
    expect(ScientificProfile::snapshot('gemini-4-hydrogen', 5)['limits'])->toMatchArray(['connect_seconds' => 5, 'http_seconds' => 15, 'job_seconds' => 60, 'lease_seconds' => 75]);
});

test('provider profile rejects contradictory configuration before any HTTP', function (string $fault) {
    $profile = ScientificProfile::providerSnapshot(5);
    match ($fault) {
        'identity' => $profile['accepted_response_models'] = ['another-model'],
        'thinking' => $profile['generation']['thinking_level'] = 'xhigh',
        'lease' => $profile['limits']['lease_seconds'] = 150,
        'retry' => $profile['limits']['retry_after_seconds'] = 180,
        'job' => $profile['limits']['job_seconds'] = 120,
        'tokens' => $profile['max_output_tokens']['P1'] = 8193,
        'bytes' => $profile['limits']['response_bytes'] = 2097153,
        'origin' => $profile['simulation_only'] = false,
        'auth' => $profile['authorization_ref'] = 'invented',
        'count' => $profile['documents'] = 5.5,
    };
    expect(fn () => ScientificProfile::assertCompatible($profile))->toThrow(ScientificFailure::class);
    Http::assertNothingSent();
})->with(['identity', 'thinking', 'lease', 'retry', 'job', 'tokens', 'bytes', 'origin', 'auth', 'count']);

test('the new client constructs the actual v1 request without credentials retries storage or background', function () {
    Http::fake([ScientificProfile::ENDPOINT => Http::response(syntheticInteraction())]);
    Http::preventStrayRequests();
    config(['gemini.allow_real' => false, 'file_search.allow_real' => false]);
    $profile = ScientificProfile::providerSnapshot(5);
    $request = ['model' => $profile['model'], 'store' => false, 'background' => false, 'input' => 'synthetic',
        'generation_config' => [...$profile['generation'], 'max_output_tokens' => 2048]];
    $response = app(ScientificClient::class)->post($request, $profile);
    expect($response->status())->toBe(200);
    Http::assertSent(fn ($sent) => $sent->url() === ScientificProfile::ENDPOINT && $sent->data() === $request
        && ! $sent->hasHeader('x-goog-api-key'));
    Http::assertSentCount(1);
});

test('live transport stays denied independently of model key presence environment and flags', function (string $fault) {
    Http::fake();
    $profile = ScientificProfile::providerSnapshot(5, 'live');
    if ($fault === 'production') {
        app()->instance('env', 'production');
    }
    if ($fault === 'flags') {
        config(['gemini.allow_real' => true, 'file_search.allow_real' => true, 'gemini.api_key' => 'synthetic-not-real']);
    }
    try {
        expect(fn () => app(ScientificClient::class)->post([], $profile))->toThrow(ScientificFailure::class, 'scientific_authorization_required');
        Http::assertNothingSent();
    } finally {
        app()->instance('env', 'testing');
    }
})->with(['testing', 'production', 'flags']);

test('Interactions decoder isolates final output and preserves every documented nonterminal state', function (string $status) {
    $raw = syntheticInteraction($status);
    $result = InteractionResponse::decode(json_encode($raw), ['gemini-3.5-flash-lite']);
    expect($result['status'])->toBe($status)->and($result['steps'])->toBe([$raw['steps'][1]])
        ->and($raw['steps'][0]['type'])->toBe('thought');
})->with(['completed', 'incomplete', 'failed', 'cancelled', 'in_progress', 'requires_action', 'requires_continuation']);

test('Interactions decoding rejects unexpected identities tools and malformed envelopes without repairing output', function (string $fault) {
    $raw = syntheticInteraction();
    match ($fault) {
        'model' => $raw['model'] = 'gemini-4-hydrogen',
        'thought' => $raw['steps'][0]['signature'] = [],
        'tool' => $raw['steps'][] = ['type' => 'google_search_call', 'id' => 'foreign'],
        'annotations' => $raw['steps'][1]['content'][0]['annotations'] = [['type' => 'file_citation']],
        'status' => $raw['status'] = 'blocked',
    };
    expect(InteractionResponse::decode(json_encode($raw), ['gemini-3.5-flash-lite']))->toBeNull();
})->with(['model', 'thought', 'tool', 'annotations', 'status']);

test('invalid empty and truncated JSON never acquires an interaction envelope', function (string $raw) {
    expect(InteractionResponse::decode($raw, ['gemini-3.5-flash-lite']))->toBeNull();
})->with(['', '{', 'null', '[]']);

test('usage remains unknown when absent partial or inconsistent and totals are never added', function () {
    $raw = syntheticInteraction();
    expect(InteractionResponse::metadata(json_encode($raw), 200)['usage']['total_input_tokens'])->toBeNull();
    $raw['usage'] = ['initial_input_tokens' => 100, 'total_input_tokens' => 100, 'total_output_tokens' => 20, 'total_thought_tokens' => 5,
        'total_tokens' => 125, 'total_cached_tokens' => 0, 'total_tool_use_tokens' => 12];
    $meta = InteractionResponse::metadata(json_encode($raw), 429, '30');
    expect($meta['usage_status'])->toBe('reported')->and($meta['usage']['total_tokens'])->toBe(125)
        ->and($meta['usage']['retrieved_context_tokens'])->toBeNull()->and($meta['quota_limited'])->toBeTrue()
        ->and($meta['retry_after_seconds'])->toBe(30);
    unset($raw['usage']['total_tokens']);
    expect(InteractionResponse::metadata(json_encode($raw), 200)['usage_status'])->toBe('partial');
    $raw['usage']['total_output_tokens'] = -1;
    expect(InteractionResponse::metadata(json_encode($raw), 200)['usage_status'])->toBe('inconsistent');
    $raw['usage'] = ['total_tokens' => 1, 'total_input_tokens' => 10];
    expect(InteractionResponse::metadata(json_encode($raw), 200)['usage_status'])->toBe('inconsistent');
});

test('File Search steps require exact linkage and never become scientific output', function () {
    $raw = syntheticInteraction();
    array_splice($raw['steps'], 1, 0, [['type' => 'file_search_call', 'id' => 'synthetic_call'],
        ['type' => 'file_search_result', 'call_id' => 'synthetic_call', 'signature' => base64_encode('synthetic')]]);
    expect(InteractionResponse::decode(json_encode($raw), ['gemini-3.5-flash-lite'], true)['steps'])->toHaveCount(3)
        ->and(InteractionResponse::decode(json_encode($raw), ['gemini-3.5-flash-lite']))->toBeNull();
    $raw['steps'][2]['call_id'] = 'another';
    expect(InteractionResponse::decode(json_encode($raw), ['gemini-3.5-flash-lite'], true))->toBeNull();
});

test('documented File Search call IDs do not impose an extra ordering on independent results', function () {
    $raw = syntheticInteraction();
    array_splice($raw['steps'], 1, 0, [['type' => 'file_search_call', 'id' => 'a'], ['type' => 'file_search_call', 'id' => 'b'],
        ['type' => 'file_search_result', 'call_id' => 'b'], ['type' => 'file_search_result', 'call_id' => 'a']]);
    expect(InteractionResponse::decode(json_encode($raw), ['gemini-3.5-flash-lite'], true))->not->toBeNull();
});

test('the client rejects unsafe response sizes and encodings even behind HTTP fake', function (string $fault) {
    Http::fake([ScientificProfile::ENDPOINT => Http::response($fault === 'size' ? str_repeat('x', 2097153) : '{}', 200,
        $fault === 'encoding' ? ['Content-Encoding' => 'gzip'] : [])]);
    Http::preventStrayRequests();
    config(['gemini.allow_real' => false, 'file_search.allow_real' => false]);
    $profile = ScientificProfile::providerSnapshot(5);
    $request = ['model' => $profile['model'], 'store' => false, 'background' => false, 'input' => 'synthetic',
        'generation_config' => [...$profile['generation'], 'max_output_tokens' => 2048]];
    expect(fn () => app(ScientificClient::class)->post($request, $profile))->toThrow(ScientificFailure::class);
    Http::assertSentCount(1);
})->with(['size', 'encoding']);

test('echoed input and diagnostic errors cannot become final scientific output', function () {
    $raw = syntheticInteraction();
    array_unshift($raw['steps'], ['type' => 'user_input', 'content' => [['type' => 'text', 'text' => 'not final output']]]);
    $decoded = InteractionResponse::decode(json_encode($raw), ['gemini-3.5-flash-lite']);
    expect($decoded['steps'])->toHaveCount(1)->and($decoded['steps'][0]['type'])->toBe('model_output');
    $raw['errors'] = [['code' => 'https://synthetic.invalid/provider-block', 'message' => 'synthetic diagnostic']];
    expect(InteractionResponse::decode(json_encode($raw), ['gemini-3.5-flash-lite']))->toBeNull()
        ->and(InteractionResponse::metadata(json_encode($raw), 200)['provider_error_codes'])->toBe(['https://synthetic.invalid/provider-block']);
});
