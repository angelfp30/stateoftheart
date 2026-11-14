<?php

use App\Actions\DeleteAccount;
use App\Models\User;
use App\Support\TestingDatabaseGuard;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(DatabaseMigrations::class);

function independentTestingConnection(): Connection
{
    $settings = config('database.connections.pgsql');
    TestingDatabaseGuard::assertConfiguration('testing', 'pgsql', $settings, false);
    $settings['name'] = 'f12_concurrency_'.bin2hex(random_bytes(8));
    $connection = DB::build($settings);
    TestingDatabaseGuard::assertIdentity($connection->selectOne('select current_database() as name')->name);
    $connection->statement("SET lock_timeout TO '200ms'");
    $connection->statement("SET statement_timeout TO '2s'");

    return $connection;
}

test('account row locks serialize project insertion and deletion in both directions', function () {
    $user = User::factory()->create();
    $first = independentTestingConnection();
    $second = independentTestingConnection();
    expect($first->selectOne('select pg_backend_pid() as id')->id)
        ->not->toBe($second->selectOne('select pg_backend_pid() as id')->id);
    $project = ['user_id' => $user->id, 'title' => 'Concurrency fixture', 'status' => 'draft'];

    try {
        $first->beginTransaction();
        $first->table('users')->where('id', $user->id)->lockForUpdate()->first();
        try {
            $second->table('projects')->insert($project);
            $this->fail('Project insertion bypassed the account deletion lock.');
        } catch (QueryException $exception) {
            expect($exception->getCode())->toBe('55P03');
        }
        $first->rollBack();

        $first->beginTransaction();
        $first->table('projects')->insert($project);
        try {
            $second->table('users')->where('id', $user->id)->lockForUpdate()->first();
            $this->fail('Account deletion bypassed a concurrent project insertion.');
        } catch (QueryException $exception) {
            expect($exception->getCode())->toBe('55P03');
        }
        $first->commit();

        expect(fn () => (new DeleteAccount)->handle($user))->toThrow(ValidationException::class)
            ->and($user->fresh())->not->toBeNull();
    } finally {
        if ($first->transactionLevel() > 0) {
            $first->rollBack();
        }
        $first->disconnect();
        $second->disconnect();
    }
});
