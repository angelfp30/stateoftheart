<?php

use App\Models\RunFileSearch;
use App\Services\FileSearch\FileSearchAdmission;
use App\Services\FileSearch\FileSearchCoordinationException;
use App\Services\FileSearch\FileSearchProviderLock;
use App\Services\FileSearch\OperationalPolicy;
use App\Support\TestingDatabaseGuard;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Http;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->loadEnvironmentFrom('.env.testing');
$app->make(Kernel::class)->bootstrap();
TestingDatabaseGuard::assertSafe($app);
Http::preventStrayRequests();
[$script, $runId, $marker] = $argv;
$preparation = RunFileSearch::findOrFail((int) $runId);
config([
    'file_search.allow_real' => false, 'file_search.provider_project_key' => $preparation->getAttribute('provider_project_key'),
    'file_search.operational_policy' => OperationalPolicy::validate($preparation->execution_policy_snapshot),
]);
app(FileSearchProviderLock::class)->exclusive($preparation->getAttribute('provider_project_key'), function ($lease) use ($preparation, $marker) {
    $admission = app(FileSearchAdmission::class);
    $owner = $preparation->run->project->user;
    $claim = $admission->claim($owner, $preparation->run_id, $lease);
    file_put_contents($marker.'.ready', 'ready');
    $end = microtime(true) + 20;
    while (! is_file($marker.'.release') && microtime(true) < $end) {
        usleep(10000);
    }
    if (! is_file($marker.'.release')) {
        throw new RuntimeException('Synthetic admission worker timed out.');
    }
    try {
        $admission->verify($owner, $claim, $lease);
        throw new RuntimeException('Expired worker retained ownership.');
    } catch (FileSearchCoordinationException $exception) {
        if ($exception->reason !== 'stale_claim') {
            throw new RuntimeException('Unexpected synthetic admission result.');
        }
    }
});
Http::assertNothingSent();
