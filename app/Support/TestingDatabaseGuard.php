<?php

namespace App\Support;

use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Application;
use RuntimeException;
use Throwable;

final class TestingDatabaseGuard
{
    public const DATABASE = 'stateoftheart_testing';

    /** @param array<string, mixed> $connection */
    public static function assertConfiguration(string $environment, string $name, array $connection, bool $cached): void
    {
        if ($environment !== 'testing' || $cached || $name !== 'pgsql'
            || ($connection['driver'] ?? null) !== 'pgsql'
            || ($connection['database'] ?? null) !== self::DATABASE
            || ! in_array($connection['url'] ?? null, [null, ''], true)
            || isset($connection['read']) || isset($connection['write'])) {
            throw new RuntimeException('Unsafe testing database configuration: only PostgreSQL stateoftheart_testing is authorized; cached config and connection overrides are forbidden.');
        }
    }

    public static function assertIdentity(mixed $name): void
    {
        if ($name !== self::DATABASE) {
            throw new RuntimeException('Unsafe actual testing database identity: execution stopped before destructive operations.');
        }
    }

    public static function assertSafe(Application $app, ?string $connectionName = null): void
    {
        $name = $connectionName ?? $app->make('config')->get('database.default');
        $settings = $app->make('config')->get('database.connections.'.$name);
        if (! is_string($name) || ! is_array($settings)) {
            throw new RuntimeException('Unsafe testing database connection.');
        }
        self::assertConfiguration((string) $app->environment(), $name, $settings, $app->configurationIsCached());

        try {
            $connection = $app->make(DatabaseManager::class)->connection($name);
            // Check the resolved configuration as well, before opening PDO.
            self::assertConfiguration((string) $app->environment(), $name, $connection->getConfig(), false);
            $identity = $connection->selectOne('select current_database() as name', [], false);
            self::assertIdentity(is_object($identity) ? ($identity->name ?? null) : null);
        } catch (Throwable) {
            // Do not propagate a PDO exception containing connection details.
            throw new RuntimeException('Testing database verification failed. No destructive operation is authorized.');
        }
    }
}
