<?php

use App\Services\FileSearch\CleanupCheckpoint;
use App\Services\FileSearch\VerificationCheckpoint;
use Tests\Support\FileSearchOperationalFixtures;

test('cleanup extends the protected checkpoint without replacing C6 history', function () {
    $before = FileSearchOperationalFixtures::checkpoint();
    $value = $before + ['cleanup' => CleanupCheckpoint::initial()];
    $validated = VerificationCheckpoint::validate($value);
    expect($validated['cleanup'])->toBe(CleanupCheckpoint::initial());
    unset($validated['cleanup']);
    expect($validated)->toBe($before);
});

test('cleanup checkpoint rejects malformed phase ownership and sensitive cursors', function (string $key, mixed $value) {
    $checkpoint = CleanupCheckpoint::initial();
    $checkpoint[$key] = $value;
    expect(fn () => CleanupCheckpoint::validate($checkpoint))->toThrow(LogicException::class);
})->with([
    ['phase', 'ready'], ['phase', 'document_delete'], ['phase', 'store_absence'],
    ['run_document_id', 1], ['pending_delete_intent_id', 1], ['last_intent_id', '1'],
    ['next_page_token', "sensitive\r\nvalue"], ['next_page_token', str_repeat('x', 4097)],
    ['page_count', 101], ['seen_page_token_hashes', ['raw-secret']],
    ['unexpected_document_names', ['https://example.invalid/private']], ['api_key', 'synthetic-secret'],
]);
