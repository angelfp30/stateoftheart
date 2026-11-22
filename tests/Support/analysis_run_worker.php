<?php

use App\Actions\CreateAnalysisRun;
use App\Models\Document;
use App\Models\Project;
use App\Services\Documents\DocumentFiles;
use App\Services\Documents\ProjectFileLock;
use App\Support\TestingDatabaseGuard;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AnalysisRunFixtures;

// Private, synthetic-only concurrency worker. Verify database before any operation.
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->loadEnvironmentFrom('.env.testing');
$app->make(Kernel::class)->bootstrap();
TestingDatabaseGuard::assertSafe($app);
Http::preventStrayRequests();
[$script, $projectId, $key, $diskRoot, $marker] = $argv;
config(['filesystems.disks.documents.root' => $diskRoot, 'gemini.allow_real' => false, 'gemini.api_key' => '']);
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
                throw new RuntimeException('Concurrency worker release timed out.');
            }
        }

        return $stream;
    }
};
$project = Project::query()->findOrFail((int) $projectId);
$run = (new CreateAnalysisRun($files, app(ProjectFileLock::class)))->handle($project->user, $project, AnalysisRunFixtures::ids($project), $key);
echo json_encode(['run_id' => $run->id], JSON_THROW_ON_ERROR);
