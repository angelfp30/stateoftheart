<?php

namespace App\Services\FileSearch;

use Illuminate\Support\Facades\Http;

final class FileSearchSimulation
{
    public static function requested(): bool
    {
        return config('file_search.simulate_store_creation') === true || app(FileSearchTrial::class)->signed();
    }

    public static function assertEnabled(): void
    {
        if (app(FileSearchTrial::class)->signed()) {
            app(FileSearchTrial::class)->assertSignedEnvironment();

            return;
        }
        // This is a testing-only flow, never an alternative production permission.
        // Check the concrete endpoint too: an allow-list can defeat the global flag.
        if (! self::requested() || ! app()->environment('testing')
            || config('file_search.allow_real') !== true
            || ! Http::preventingStrayRequests()
            || Http::createPendingRequest()->isAllowedRequestUrl('https://generativelanguage.googleapis.com/v1beta/fileSearchStores')) {
            throw new FileSearchCoordinationException('simulation_not_authorized');
        }
    }

    public static function documentsRequested(): bool
    {
        return config('file_search.simulate_document_preparation') === true || app(FileSearchTrial::class)->signed();
    }

    public static function assertDocumentsEnabled(): void
    {
        self::assertEnabled();
        if (! self::documentsRequested()) {
            throw new FileSearchCoordinationException('document_simulation_not_authorized');
        }
    }

    public static function inventoryRequested(): bool
    {
        return config('file_search.simulate_inventory_verification') === true || app(FileSearchTrial::class)->signed();
    }

    public static function assertInventoryEnabled(): void
    {
        self::assertDocumentsEnabled();
        if (! self::inventoryRequested()) {
            throw new FileSearchCoordinationException('inventory_simulation_not_authorized');
        }
    }

    public static function cleanupRequested(): bool
    {
        return config('file_search.simulate_cleanup') === true || app(FileSearchTrial::class)->signed();
    }

    public static function assertCleanupEnabled(): void
    {
        self::assertDocumentsEnabled();
        if (! self::cleanupRequested()) {
            throw new FileSearchCoordinationException('cleanup_simulation_not_authorized');
        }
    }
}
