<?php

use App\Models\RunFileSearch;
use App\Services\FileSearch\FileSearchCoordinationException;
use App\Services\FileSearch\FileSearchSimulation;
use App\Services\FileSearch\FileSearchStoreCreation;
use App\Services\FileSearch\OperationalPolicy;
use App\Support\TestingDatabaseGuard;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->loadEnvironmentFrom('.env.testing');
$app->make(Kernel::class)->bootstrap();
TestingDatabaseGuard::assertSafe($app);
[$script, $runId, $diskRoot, $marker, $mode] = $argv;
$preparation = RunFileSearch::findOrFail((int) $runId);
config([
    'filesystems.disks.documents.root' => $diskRoot,
    'file_search.simulate_store_creation' => true, 'file_search.allow_real' => true,
    'file_search.api_key' => 'synthetic-child-key',
    'file_search.provider_project_key' => $preparation->getAttribute('provider_project_key'),
    'file_search.operational_policy' => OperationalPolicy::validate($preparation->execution_policy_snapshot),
]);
Storage::forgetDisk('documents');
Bus::fake();
// The parent's facade/fakes are not inherited. Fail closed before installing our own.
try {
    FileSearchSimulation::assertEnabled();
    throw new RuntimeException('Unprotected child transport was accepted.');
} catch (FileSearchCoordinationException $exception) {
    if ($exception->reason !== 'simulation_not_authorized') {
        throw new RuntimeException('Unexpected synthetic guard result.');
    }
}
Http::preventStrayRequests();
if ($mode === 'no_fake') {
    Http::fake([]); // No matching fake: Laravel must block instead of reaching the network.
    if (app(FileSearchStoreCreation::class)->handle($preparation->run_id)) {
        throw new RuntimeException('Unstubbed store was confirmed.');
    }
    Http::assertNothingSent();
} else {
    Http::fake(function () use ($marker) {
        if (DB::transactionLevel() !== 0) {
            throw new RuntimeException('Transaction spans synthetic HTTP.');
        }
        file_put_contents($marker.'.ready', 'ready');
        $end = microtime(true) + 20;
        while (! is_file($marker.'.release') && microtime(true) < $end) {
            usleep(10000);
        }
        if (! is_file($marker.'.release')) {
            throw new RuntimeException('Synthetic store worker timed out.');
        }

        return Http::response(['name' => 'fileSearchStores/synthetic-child']);
    });
    $confirmed = app(FileSearchStoreCreation::class)->handle($preparation->run_id);
    if ($confirmed !== ($mode === 'normal')) {
        throw new RuntimeException('Unexpected synthetic store outcome.');
    }
    Http::assertSentCount(1);
}
echo 'synthetic-worker-safe';
