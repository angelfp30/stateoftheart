<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\FileSearchFixtures;
use Tests\Support\FileSearchOperationalFixtures as Fixtures;

beforeEach(function () {
    Storage::fake('documents', ['throw' => true]);
    Http::preventStrayRequests();
    Http::fake();
});

function assertOperationalSqlRejected(Closure $operation, array $states = ['23514']): void
{
    try {
        DB::transaction($operation);
    } catch (QueryException $exception) {
        preg_match('/\b(?:fspc|rfs|fso)_[a-z_]+\b/', $exception->errorInfo[2] ?? '', $constraint);
        expect($exception->getCode())->toBeIn($states, 'SQLSTATE '.$exception->getCode().'; constraint '.($constraint[0] ?? 'unavailable'));

        return;
    }
    test()->fail('Invalid operational SQL was accepted.');
}

test('PostgreSQL rejects incomplete request lease date and checkpoint shapes', function (array $changes) {
    $preparation = Fixtures::preparation();
    assertOperationalSqlRejected(fn () => DB::table('run_file_search')->where('run_id', $preparation->run_id)->update($changes));
})->with([
    [['provider_project_key' => null]], [['requested_by_user_id' => null]],
    [['requested_at' => null]], [['execution_policy_snapshot' => null]],
    [['lease_token' => '11111111-1111-4111-8111-111111111111']], [['lease_expires_at' => '2099-01-01T00:00:00Z']],
    [['requested_at' => '2000-01-01T00:00:00Z']], [['next_action_at' => '2000-01-01T00:00:00Z']],
    [['lease_token' => '11111111-1111-4111-8111-111111111111', 'lease_expires_at' => '2000-01-01T00:00:00Z']],
    [['verification_checkpoint' => '']], [['verification_checkpoint' => str_repeat('a', 32769)]],
]);

test('PostgreSQL rejects invalid provider identity pause dates and partial permits', function (array $changes) {
    $control = Fixtures::control();
    assertOperationalSqlRejected(fn () => DB::table('file_search_provider_controls')->where('provider_project_key', $control->getKey())->update($changes));
})->with([
    [['provider_project_key' => 'projects/0123']], [['provider_project_key' => 'user-1']],
    [['pause_code' => 'raw secret detail']], [['paused_until' => '2099-01-01T00:00:00Z']],
    [['updated_at' => '2000-01-01T00:00:00Z']], [['next_request_at' => '2000-01-01T00:00:00Z']],
    [['busy_run_id' => 1]], [['busy_intent_id' => 1]], [['busy_token' => '11111111-1111-4111-8111-111111111111']],
]);

test('PostgreSQL validates both policy snapshots independently of model events', function (mixed $policy) {
    $preparation = Fixtures::preparation();
    $json = json_encode($policy, JSON_THROW_ON_ERROR);
    assertOperationalSqlRejected(fn () => DB::table('run_file_search')->where('run_id', $preparation->run_id)->update(['execution_policy_snapshot' => $json]));
    assertOperationalSqlRejected(fn () => DB::table('file_search_provider_controls')->where('provider_project_key', $preparation->providerControl->getKey())->update(['policy_snapshot' => $json]));
})->with([
    'scalar' => [42], 'array' => [[]], 'null json' => [null], 'missing' => [['version' => 1]],
    'extra' => [array_replace(Fixtures::policy(), ['api_key' => 'synthetic'])],
    'version' => [array_replace(Fixtures::policy(), ['version' => 2])],
    'numeric string' => [array_replace(Fixtures::policy(), ['max_input_bytes' => '1000'])],
    'negative' => [array_replace(Fixtures::policy(), ['max_input_bytes' => -1])],
    'fraction' => [array_replace(Fixtures::policy(), ['max_input_bytes' => 1.5])],
    'capacity' => [array_replace(Fixtures::policy(), ['max_concurrent_requests' => 2])],
    'pages' => [array_replace(Fixtures::policy(), ['max_pages_per_verification' => 101])],
    'window' => [array_replace(Fixtures::policy(), ['document_window_seconds' => 3601])],
]);

test('compound foreign keys bind busy scope intent and lease to the same run', function () {
    DB::statement("SET LOCAL TIME ZONE 'UTC'");
    $this->travelTo(now()->startOfSecond()->addMicroseconds(500000));
    $first = Fixtures::preparation();
    $second = Fixtures::preparation(Fixtures::control('projects/987654321012'));
    $intent = FileSearchFixtures::intent($first);
    $otherIntent = FileSearchFixtures::intent($second);
    $token = (string) Str::uuid();
    $first->forceFill(['lease_token' => $token, 'lease_expires_at' => now()->addMinutes(5)])->save();
    // Query Builder formats DateTime bindings to seconds without an offset.
    // Preserve both so the fixture satisfies the date CHECK before testing FKs.
    $timestamp = now()->format('Y-m-d H:i:s.uP');
    $data = ['busy_run_id' => $first->run_id, 'busy_intent_id' => $intent->id, 'busy_token' => $token, 'busy_since' => $timestamp, 'updated_at' => $timestamp];
    expect(DB::table('file_search_provider_controls')->where('provider_project_key', $first->providerControl->getKey())->update($data))->toBe(1);
    foreach ([['busy_run_id' => $second->run_id], ['busy_intent_id' => $otherIntent->id], ['busy_token' => (string) Str::uuid()]] as $changes) {
        assertOperationalSqlRejected(fn () => DB::table('file_search_provider_controls')->where('provider_project_key', $first->providerControl->getKey())->update([...$data, ...$changes]), ['23503']);
    }
    assertOperationalSqlRejected(fn () => DB::table('run_file_search')->where('run_id', $first->run_id)->update(['requested_by_user_id' => PHP_INT_MAX]), ['23503']);
    assertOperationalSqlRejected(fn () => DB::table('file_search_provider_controls')->where('provider_project_key', $first->providerControl->getKey())->delete(), ['23503', '23001']);
});

test('mutation fingerprints are unique while read intentions remain repeatable', function () {
    $preparation = Fixtures::preparation();
    $intent = FileSearchFixtures::intent($preparation);
    $row = $intent->getAttributes();
    unset($row['id']);
    $row['event_key'] = (string) Str::uuid();
    assertOperationalSqlRejected(fn () => DB::table('file_search_operations')->insert($row), ['23505']);
    $row['kind'] = 'get_store';
    DB::table('file_search_operations')->insert($row);
    DB::table('file_search_operations')->insert([...$row, 'event_key' => (string) Str::uuid()]);
    expect($preparation->operations()->count())->toBe(3);
});
