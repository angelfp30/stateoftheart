<?php

use App\Jobs\AdvanceFileSearchPreparation;
use App\Services\FileSearch\FileSearchAdmission;
use App\Services\FileSearch\FileSearchCoordinationException;
use App\Services\FileSearch\FileSearchSimulation;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

pest()->extend(TestCase::class);

test('technical timeouts retain margin but never serve as an exclusion guarantee', function () {
    $job = new AdvanceFileSearchPreparation(1);
    expect(config('file_search.profile.limits.request_timeout_seconds'))->toBeLessThan($job->timeout)
        ->and($job->timeout)->toBeLessThan(FileSearchAdmission::LEASE_SECONDS)
        ->and(config('queue.connections.database.retry_after'))->toBeGreaterThan($job->timeout);
    Http::assertNothingSent();
});

test('store simulation is explicitly disabled by default', function () {
    Http::preventStrayRequests();
    Http::fake();
    expect(FileSearchSimulation::requested())->toBeFalse()
        ->and(fn () => FileSearchSimulation::assertEnabled())->toThrow(FileSearchCoordinationException::class);
    Http::assertNothingSent();
});

test('inventory simulation needs its own opt-in and retains all document simulation protections', function () {
    Http::fake();
    config(['file_search.simulate_store_creation' => true, 'file_search.simulate_document_preparation' => true,
        'file_search.allow_real' => true]);
    expect(FileSearchSimulation::inventoryRequested())->toBeFalse()
        ->and(fn () => FileSearchSimulation::assertInventoryEnabled())->toThrow(FileSearchCoordinationException::class);
    config(['file_search.simulate_inventory_verification' => true]);
    FileSearchSimulation::assertInventoryEnabled();
    config(['file_search.simulate_document_preparation' => false]);
    expect(fn () => FileSearchSimulation::assertInventoryEnabled())->toThrow(FileSearchCoordinationException::class);
    Http::assertNothingSent();
});

test('manual cleanup requires its own opt in and all document transport guards', function () {
    Http::fake();
    config(['file_search.simulate_store_creation' => true, 'file_search.simulate_document_preparation' => true,
        'file_search.allow_real' => true]);
    expect(FileSearchSimulation::cleanupRequested())->toBeFalse()
        ->and(fn () => FileSearchSimulation::assertCleanupEnabled())->toThrow(FileSearchCoordinationException::class);
    config(['file_search.simulate_cleanup' => true]);
    FileSearchSimulation::assertCleanupEnabled();
    config(['file_search.simulate_document_preparation' => false]);
    expect(fn () => FileSearchSimulation::assertCleanupEnabled())->toThrow(FileSearchCoordinationException::class);
    Http::assertNothingSent();
});

test('store simulation requires testing and a blocked real transport', function (string $environment, bool $allow, bool $prevent, bool $allowEndpoint, bool $accepted) {
    config(['file_search.simulate_store_creation' => true, 'file_search.allow_real' => $allow]);
    $this->app->instance('env', $environment);
    Http::fake();
    Http::preventStrayRequests($prevent);
    if ($allowEndpoint) {
        Http::allowStrayRequests(['https://generativelanguage.googleapis.com/*']);
    }
    try {
        if ($accepted) {
            FileSearchSimulation::assertEnabled();
            expect(true)->toBeTrue();
        } else {
            expect(fn () => FileSearchSimulation::assertEnabled())->toThrow(FileSearchCoordinationException::class);
        }
        Http::assertNothingSent();
    } finally {
        $this->app->instance('env', 'testing');
    }
})->with([
    ['testing', true, true, false, true],
    ['production', true, true, false, false],
    ['local', true, true, false, false],
    ['testing', false, true, false, false],
    ['testing', true, false, false, false],
    ['testing', true, true, true, false],
]);
