<?php

use App\Actions\RequestFileSearchPreparation;
use App\Models\AnalysisRun;
use App\Models\Document;
use App\Services\Documents\DocumentFiles;
use App\Services\Documents\ProjectFileLock;
use App\Support\TestingDatabaseGuard;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FileSearchOperationalFixtures;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->loadEnvironmentFrom('.env.testing');
$app->make(Kernel::class)->bootstrap();
TestingDatabaseGuard::assertSafe($app);
Http::preventStrayRequests();
Bus::fake();
[$script, $runId, $diskRoot, $marker] = $argv;
config([
    'filesystems.disks.documents.root' => $diskRoot, 'file_search.allow_real' => false,
    'file_search.provider_project_key' => 'projects/123456789012',
    'file_search.operational_policy' => FileSearchOperationalFixtures::policy(),
]);
Storage::forgetDisk('documents');
$files = new class($marker) extends DocumentFiles
{
    private bool $paused = false;

    public function __construct(private string $marker) {}

    public function verifiedStream(Document $document): mixed
    {
        $stream = parent::verifiedStream($document);
        if (! $this->paused) {
            $this->paused = true;
            file_put_contents($this->marker.'.ready', 'ready');
            $end = microtime(true) + 15;
            while (! is_file($this->marker.'.release') && microtime(true) < $end) {
                usleep(10000);
            }
            if (! is_file($this->marker.'.release')) {
                fclose($stream);
                throw new RuntimeException('Request worker timed out.');
            }
        }

        return $stream;
    }
};
$run = AnalysisRun::query()->findOrFail((int) $runId);
$preparation = (new RequestFileSearchPreparation($files, app(ProjectFileLock::class)))->handle($run->project->user, $run);
echo json_encode(['correlation_key' => $preparation->correlation_key], JSON_THROW_ON_ERROR);
