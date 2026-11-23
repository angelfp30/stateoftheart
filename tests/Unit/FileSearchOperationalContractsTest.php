<?php

use App\Services\FileSearch\FileSearchException;
use App\Services\FileSearch\FileSearchGateway;
use App\Services\FileSearch\OperationalPolicy;
use App\Services\FileSearch\VerificationCheckpoint;
use Illuminate\Support\Facades\Http;
use Tests\Support\FileSearchOperationalFixtures as Fixtures;
use Tests\TestCase;

pest()->extend(TestCase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    Http::fake();
});

test('C1 defaults have no project no authorized capacity and no monetary assumptions', function () {
    $policy = OperationalPolicy::validate(config('file_search.operational_policy'));
    expect(config('file_search.allow_real'))->toBeFalse()
        ->and(config('file_search.provider_project_key'))->toBeNull()
        ->and($policy)->toBe(OperationalPolicy::defaults())
        ->and($policy['min_request_interval_seconds'])->toBeNull();
    foreach ($policy as $key => $value) {
        if (! in_array($key, ['version', 'max_concurrent_requests', 'min_request_interval_seconds'], true)) {
            expect($value)->toBe(0);
        }
    }
    Http::assertNothingSent();
});

test('project identities require an explicit canonical project number', function (mixed $value, bool $valid) {
    expect(OperationalPolicy::validProjectKey($value))->toBe($valid);
})->with([
    ['projects/123456789012', true], ['projects/1', true], [null, false], ['', false],
    ['123456789012', false], ['projects/0123', false], ['projects/user-1', false],
    ['projects/123?key=secret', false], ['https://example.invalid/projects/123', false],
    [123456, false], [[], false], ["projects/123\n", false], ['projects/'.str_repeat('1', 21), false],
]);

test('gateway refuses missing or invalid provider identity before HTTP even with its switch enabled', function (mixed $key) {
    config(['file_search.allow_real' => true, 'file_search.api_key' => 'synthetic-gateway-secret', 'file_search.provider_project_key' => $key]);
    expect(fn () => (new FileSearchGateway)->createStore('synthetic'))->toThrow(FileSearchException::class);
    Http::assertNothingSent();
})->with([null, '', 'user-1', 'projects/0123']);

test('operational policy is strict bounded and normalized', function () {
    expect(OperationalPolicy::validate(array_reverse(Fixtures::policy(), true)))->toBe(Fixtures::policy());
    expect(OperationalPolicy::configured('projects/123456789012', Fixtures::policy()))->toBe(Fixtures::policy());
    expect(fn () => OperationalPolicy::configured(null, Fixtures::policy()))->toThrow(LogicException::class);
    expect(fn () => OperationalPolicy::configured('projects/123456789012', OperationalPolicy::defaults()))->toThrow(LogicException::class);
});

test('operational policy rejects unsupported or inconsistent values', function (string $key, mixed $value) {
    $policy = Fixtures::policy();
    $policy[$key] = $value;
    expect(fn () => OperationalPolicy::validate($policy))->toThrow(LogicException::class);
})->with([
    ['version', 2], ['version', '1'], ['max_concurrent_requests', 2],
    ['min_request_interval_seconds', 0], ['min_request_interval_seconds', 1.5],
    ['max_requests_per_window', -1], ['max_requests_per_preparation', '100'],
    ['max_polls_per_document', 101], ['max_pages_per_verification', 101],
    ['max_input_bytes', 262144001], ['cleanup_request_reserve', 1001],
    ['document_window_seconds', 3601], ['api_key', 'synthetic-private-value'],
    ['reserved_usd', 1], ['max_requests_per_window', 2147483648],
]);

test('operational policy rejects missing fields and non objects', function () {
    $policy = Fixtures::policy();
    unset($policy['max_input_bytes']);
    foreach ([$policy, null, false, 'synthetic-private-value'] as $invalid) {
        expect(fn () => OperationalPolicy::validate($invalid))->toThrow(LogicException::class);
    }
});

test('checkpoint accepts only the bounded verification schema', function () {
    expect(VerificationCheckpoint::validate(Fixtures::checkpoint()))->toBe(Fixtures::checkpoint());
});

test('checkpoint rejects malformed sensitive or oversized state', function (string $key, mixed $value) {
    $checkpoint = Fixtures::checkpoint();
    $checkpoint[$key] = $value;
    expect(fn () => VerificationCheckpoint::validate($checkpoint))->toThrow(LogicException::class);
})->with([
    ['version', '1'], ['phase', 'upload'], ['started_at', '2026-02-30T00:00:00Z'],
    ['started_at', 'not-a-date'], ['last_checked_at', '2020-01-01T00:00:00Z'],
    ['next_position', 0], ['next_position', 52], ['page_count', 0], ['page_count', 101],
    ['next_page_token', "synthetic\r\nsecret"], ['next_page_token', str_repeat('a', 4097)],
    ['seen_run_document_ids', [1, 1]], ['seen_run_document_ids', ['1']],
    ['seen_run_document_ids', range(1, 51)], ['seen_page_token_hashes', ['raw-token']],
    ['api_key', 'synthetic-private-value'], ['upload_session', 'https://example.invalid/private'],
    ['phase', 'store'], ['seen_run_document_ids', new stdClass],
]);

test('contract validation exceptions redact sensitive arguments with PHP trace arguments enabled', function () {
    $previous = ini_set('zend.exception_ignore_args', '0');
    try {
        $secret = 'synthetic-checkpoint-sensitive-marker';
        foreach ([fn () => OperationalPolicy::validate(['api_key' => $secret]), fn () => VerificationCheckpoint::validate(['next_page_token' => $secret])] as $validate) {
            try {
                $validate();
                test()->fail('Invalid contract accepted.');
            } catch (LogicException $exception) {
                expect($exception->getMessage().$exception->getTraceAsString().json_encode($exception->getTrace()))->not->toContain($secret);
                expect($exception->getPrevious())->toBeNull();
            }
        }
    } finally {
        ini_set('zend.exception_ignore_args', $previous);
    }
});
