<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\FileSearchFixtures as Fixtures;

beforeEach(fn () => Storage::fake('documents', ['throw' => true]));

function assertFileSearchConstraint(Closure $operation, array $states = ['23514']): void
{
    try {
        DB::transaction($operation);
    } catch (QueryException $exception) {
        expect($exception->getCode())->toBeIn($states);

        return;
    }
    test()->fail('Invalid File Search SQL was accepted.');
}

test('PostgreSQL rejects malformed preparation states identities and dates', function (array $changes) {
    $preparation = Fixtures::preparation();
    assertFileSearchConstraint(fn () => DB::table('run_file_search')->where('run_id', $preparation->run_id)->update($changes));
})->with([
    [['preparation_status' => 'unknown']], [['cleanup_status' => 'unknown']],
    [['preparation_status' => 'ready']], [['preparation_status' => 'failed']],
    [['preparation_status' => 'paused']], [['cleanup_status' => 'completed']],
    [['error_code' => 'raw provider error']], [['remote_store_name' => 'https://example.invalid/store']],
    [['remote_store_name' => 'fileSearchStores/UPPER']],
    [['ready_at' => '2000-01-01T00:00:00Z']], [['updated_at' => '2000-01-01T00:00:00Z']],
]);

test('PostgreSQL rejects malformed document states identities and dates', function (array $changes) {
    $document = Fixtures::preparation()->documents()->first();
    assertFileSearchConstraint(fn () => DB::table('run_file_search_documents')->where('run_document_id', $document->run_document_id)->update($changes));
})->with([
    [['status' => 'unknown']], [['provider_state' => 'unknown']], [['status' => 'active']],
    [['status' => 'indexing']], [['status' => 'delete_pending']], [['status' => 'deleted']],
    [['status' => 'needs_review']], [['error_code' => 'raw response']],
    [['remote_document_name' => 'fileSearchStores/unbound/documents/doc']],
    [['remote_operation_name' => 'fileSearchStores/unbound/upload/operations/op']],
    [['deleted_at' => '2000-01-01T00:00:00Z']], [['active_at' => '2000-01-01T00:00:00Z']],
]);

test('PostgreSQL enforces unique preparation selection association and remote resources', function () {
    $preparation = Fixtures::preparation();
    assertFileSearchConstraint(fn () => DB::table('run_file_search')->insert($preparation->getAttributes()), ['23505']);
    $document = $preparation->documents()->first();
    assertFileSearchConstraint(fn () => DB::table('run_file_search_documents')->insert($document->getAttributes()), ['23505']);
    $other = Fixtures::preparation();
    DB::table('run_file_search')->where('run_id', $preparation->run_id)->update(['remote_store_name' => 'fileSearchStores/own']);
    assertFileSearchConstraint(fn () => DB::table('run_file_search')->where('run_id', $other->run_id)->update(['remote_store_name' => 'fileSearchStores/own']), ['23505']);
    $documents = $preparation->documents;
    $binding = ['remote_store_name' => 'fileSearchStores/own', 'remote_document_name' => 'fileSearchStores/own/documents/doc', 'remote_operation_name' => 'fileSearchStores/own/operations/op'];
    DB::table('run_file_search_documents')->where('run_document_id', $documents[0]->run_document_id)->update($binding);
    assertFileSearchConstraint(fn () => DB::table('run_file_search_documents')->where('run_document_id', $documents[1]->run_document_id)->update($binding), ['23505']);
});

test('compound foreign keys prevent foreign runs documents stores and intent observations', function () {
    $preparation = Fixtures::preparation();
    $other = Fixtures::preparation();
    $document = $preparation->documents()->first();
    DB::table('run_file_search')->where('run_id', $other->run_id)->update(['remote_store_name' => 'fileSearchStores/foreign']);
    assertFileSearchConstraint(fn () => DB::table('run_file_search_documents')->where('run_document_id', $document->run_document_id)->update(['run_id' => $other->run_id]), ['23503']);
    assertFileSearchConstraint(fn () => DB::table('run_file_search_documents')->where('run_document_id', $document->run_document_id)->update(['remote_store_name' => 'fileSearchStores/foreign']), ['23503']);
    $intent = Fixtures::intent($preparation, $document->run_document_id);
    $observation = [...$intent->getAttributes(), 'event_key' => (string) Str::uuid(), 'intent_id' => $intent->id, 'state' => 'dispatched'];
    unset($observation['id']);
    assertFileSearchConstraint(fn () => DB::table('file_search_operations')->insert([...$observation, 'run_id' => $other->run_id]), ['23503']);
    assertFileSearchConstraint(fn () => DB::table('file_search_operations')->insert([...$observation, 'kind' => 'finish_upload']), ['23503']);
    $otherId = $other->documents()->first()->run_document_id;
    assertFileSearchConstraint(fn () => DB::table('file_search_operations')->insert([...$observation, 'run_document_id' => $otherId, 'subject_key' => 'document:'.$otherId]), ['23503']);
    foreach (['run_file_search', 'analysis_runs'] as $table) {
        assertFileSearchConstraint(fn () => DB::table($table)->where($table === 'analysis_runs' ? 'id' : 'run_id', $preparation->run_id)->delete(), ['23503', '23001']);
    }
    assertFileSearchConstraint(fn () => DB::table('run_documents')->where('id', $document->run_document_id)->delete(), ['23503', '23001']);
    assertFileSearchConstraint(fn () => DB::table('run_file_search_documents')->where('run_document_id', $document->run_document_id)->delete(), ['23503', '23001']);
});

test('PostgreSQL validates operation states identifiers usage and nullable unknown consumption', function (array $changes) {
    $intent = Fixtures::intent(Fixtures::preparation());
    assertFileSearchConstraint(fn () => DB::table('file_search_operations')->where('id', $intent->id)->update($changes));
})->with([
    [['state' => 'unknown']], [['kind' => 'generate_science']], [['state' => 'confirmed']],
    [['request_fingerprint' => null]], [['request_fingerprint' => 'bad']],
    [['subject_key' => 'document:123']], [['kind' => 'start_upload']],
    [['http_status' => 600]], [['reported_tokens' => -1]], [['reserved_usd' => -1]], [['estimated_usd' => -1]],
    [['error_code' => 'unsafe detail']], [['remote_resource_name' => 'https://example.invalid/session']],
]);

test('PostgreSQL prevents duplicate events and contradictory terminal outcomes', function () {
    $intent = Fixtures::intent(Fixtures::preparation());
    assertFileSearchConstraint(fn () => DB::table('file_search_operations')->insert($intent->getAttributes()), ['23505']);
    $row = [...$intent->getAttributes(), 'event_key' => (string) Str::uuid(), 'intent_id' => $intent->id, 'state' => 'confirmed'];
    unset($row['id']);
    DB::table('file_search_operations')->insert($row);
    assertFileSearchConstraint(fn () => DB::table('file_search_operations')->insert([...$row, 'event_key' => (string) Str::uuid(), 'state' => 'rejected', 'error_code' => 'failure']), ['23505']);
    assertFileSearchConstraint(fn () => DB::table('file_search_operations')->where('id', $intent->id)->delete(), ['23503', '23001']);
});

test('all operational timestamps and required identities remain mandatory', function () {
    $preparation = Fixtures::preparation();
    $document = $preparation->documents()->first();
    foreach (['created_at', 'updated_at', 'correlation_key'] as $column) {
        assertFileSearchConstraint(fn () => DB::table('run_file_search')->where('run_id', $preparation->run_id)->update([$column => null]), ['23502']);
        assertFileSearchConstraint(fn () => DB::table('run_file_search_documents')->where('run_document_id', $document->run_document_id)->update([$column => null]), ['23502']);
    }
    $intent = Fixtures::intent($preparation);
    foreach (['created_at', 'event_key', 'run_id', 'subject_key'] as $column) {
        assertFileSearchConstraint(fn () => DB::table('file_search_operations')->where('id', $intent->id)->update([$column => null]), ['23502']);
    }
});
