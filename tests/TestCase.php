<?php

namespace Tests;

use App\Support\TestingDatabaseGuard;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;
use Laravel\Fortify\Features;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function createApplication(): Application
    {
        $app = parent::createApplication();
        TestingDatabaseGuard::assertSafe($app);

        return $app;
    }

    /** Keep disposable DB isolation without invoking intentionally irreversible migration downs. */
    protected function setUpTraits()
    {
        $uses = $this->traitsUsedByTest ?? class_uses_recursive(static::class);
        if (! isset($uses[DatabaseMigrations::class])) {
            return parent::setUpTraits();
        }
        // Preserve the existing fresh-before-test lifecycle and all unrelated trait hooks.
        unset($this->traitsUsedByTest[DatabaseMigrations::class]);
        try {
            TestingDatabaseGuard::assertSafe($this->app);
            $this->beforeRefreshingDatabase();
            $this->refreshTestDatabase();
            $this->afterRefreshingDatabase();
            $this->beforeApplicationDestroyed(function (): void {
                TestingDatabaseGuard::assertSafe($this->app);
                $this->artisan('db:wipe')->assertSuccessful();
                RefreshDatabaseState::$migrated = false;
            });
            parent::setUpTraits();

            return $uses;
        } finally {
            $this->traitsUsedByTest = $uses;
        }
    }

    protected function skipUnlessFortifyHas(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }
}
