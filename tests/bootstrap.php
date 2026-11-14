<?php

use App\Support\TestingDatabaseGuard;
use Illuminate\Database\DatabaseServiceProvider;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Bootstrap\LoadEnvironmentVariables;

require dirname(__DIR__).'/vendor/autoload.php';

$app = require dirname(__DIR__).'/bootstrap/app.php';
if ($app->configurationIsCached()) {
    throw new RuntimeException('Tests refuse cached application configuration. Clear the cache before running tests.');
}
// Preflight without booting application exception handlers outside a test case.
$app->bootstrapWith([LoadEnvironmentVariables::class, LoadConfiguration::class]);
$app->register(DatabaseServiceProvider::class);
TestingDatabaseGuard::assertSafe($app);
$app->make('db')->disconnect();
