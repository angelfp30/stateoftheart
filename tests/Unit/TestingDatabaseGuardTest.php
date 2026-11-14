<?php

use App\Support\TestingDatabaseGuard;

test('the testing guard accepts only its explicit PostgreSQL database', function () {
    $safe = ['driver' => 'pgsql', 'database' => 'stateoftheart_testing', 'url' => null];
    TestingDatabaseGuard::assertConfiguration('testing', 'pgsql', $safe, false);
    TestingDatabaseGuard::assertIdentity('stateoftheart_testing');
    expect(true)->toBeTrue();
});

test('the testing guard rejects unsafe configuration before opening a connection', function (string $environment, string $name, array $changes, bool $cached) {
    $settings = array_replace(['driver' => 'pgsql', 'database' => 'stateoftheart_testing', 'url' => null], $changes);
    expect(fn () => TestingDatabaseGuard::assertConfiguration($environment, $name, $settings, $cached))
        ->toThrow(RuntimeException::class);
})->with([
    'development environment' => ['local', 'pgsql', [], false],
    'development database' => ['testing', 'pgsql', ['database' => 'stateoftheart'], false],
    'other database' => ['testing', 'pgsql', ['database' => 'another_testing'], false],
    'SQLite' => ['testing', 'sqlite', ['driver' => 'sqlite'], false],
    'URL override' => ['testing', 'pgsql', ['url' => 'postgresql://invalid/unauthorized'], false],
    'read override' => ['testing', 'pgsql', ['read' => ['database' => 'other']], false],
    'write override' => ['testing', 'pgsql', ['write' => ['database' => 'other']], false],
    'configuration cache' => ['testing', 'pgsql', [], true],
    'unapproved alias' => ['testing', 'alternate', [], false],
]);

test('the actual database name is checked independently from configured names', function () {
    foreach (['stateoftheart', 'another_testing', null, 'stateoftheart_testing_1'] as $name) {
        expect(fn () => TestingDatabaseGuard::assertIdentity($name))->toThrow(RuntimeException::class);
    }
});
