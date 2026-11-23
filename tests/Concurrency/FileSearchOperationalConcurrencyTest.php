<?php

use App\Support\TestingDatabaseGuard;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\FileSearchOperationalFixtures as Fixtures;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(DatabaseMigrations::class);

function operationalTestingConnection(): Connection
{
    $settings = config('database.connections.pgsql');
    TestingDatabaseGuard::assertConfiguration('testing', 'pgsql', $settings, false);
    $settings['name'] = 'operational_concurrency_'.bin2hex(random_bytes(8));
    $connection = DB::build($settings);
    TestingDatabaseGuard::assertIdentity($connection->selectOne('select current_database() as name')->name);
    $connection->statement("SET lock_timeout TO '200ms'");
    $connection->statement("SET statement_timeout TO '2s'");

    return $connection;
}

test('provider project identity serializes simultaneous inserts without depending on a user or API key', function () {
    Http::preventStrayRequests();
    $first = operationalTestingConnection();
    $second = operationalTestingConnection();
    $row = ['provider_project_key' => 'projects/123456789012', 'policy_snapshot' => json_encode(Fixtures::policy()), 'created_at' => now(), 'updated_at' => now()];
    try {
        expect($first->selectOne('select pg_backend_pid() as id')->id)->not->toBe($second->selectOne('select pg_backend_pid() as id')->id);
        $first->beginTransaction();
        $first->table('file_search_provider_controls')->insert($row);
        try {
            $second->table('file_search_provider_controls')->insert($row);
            test()->fail('Concurrent provider insert bypassed the unique identity.');
        } catch (QueryException $exception) {
            expect($exception->getCode())->toBe('55P03');
        }
        $first->commit();
        try {
            $second->table('file_search_provider_controls')->insert($row);
            test()->fail('Duplicate provider identity was accepted.');
        } catch (QueryException $exception) {
            expect($exception->getCode())->toBe('23505');
        }
        expect($second->table('file_search_provider_controls')->count())->toBe(1);
        Http::assertNothingSent();
    } finally {
        if ($first->transactionLevel() > 0) {
            $first->rollBack();
        }
        $first->disconnect();
        $second->disconnect();
    }
});
