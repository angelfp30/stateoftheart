<?php

use App\Actions\DeleteDocument;
use App\Actions\DownloadDocument;
use App\Actions\UploadDocument;
use App\Models\Document;
use App\Models\Project;
use App\Services\Documents\DocumentFiles;
use App\Support\TestingDatabaseGuard;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Tests\Support\PdfFixtureFactory;

// Internal test worker; never routed or copied under public/.
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->loadEnvironmentFrom('.env.testing');
$app->make(Kernel::class)->bootstrap();
TestingDatabaseGuard::assertSafe($app);
[$script,$mode,$projectId,$documentId,$diskRoot,$marker] = $argv;
config(['filesystems.disks.documents.root' => $diskRoot]);
Storage::forgetDisk('documents');
$project = Project::query()->findOrFail((int) $projectId);
$document = $project->documents()->findOrFail((int) $documentId);
$wait = static function () use ($marker): void {
    file_put_contents($marker.'.ready', 'ready');
    $end = microtime(true) + 12;
    while (! is_file($marker.'.release') && microtime(true) < $end) {
        usleep(10000);
    }
};
if ($mode === 'download') {
    $response = app(DownloadDocument::class)->handle($project->user, $project, $document);
    $callback = $response->getCallback();
    $response->setCallback(static function () use ($wait, $callback): void {
        $wait();
        $callback();
    });
    ob_start();
    $response->sendContent();
    $bytes = ob_get_clean();
    echo json_encode(['download_hash' => hash('sha256', $bytes), 'bytes' => strlen($bytes)]);
} elseif ($mode === 'write') {
    $source = $marker.'.pdf';
    $bytes = PdfFixtureFactory::make('text');
    file_put_contents($source, $bytes);
    $file = new UploadedFile($source, 'sample.pdf', 'application/pdf', null, true);
    $files = new class($wait) extends DocumentFiles
    {
        public function __construct(private Closure $wait) {}

        public function matches(Document $document, string $path): bool
        {
            ($this->wait)();

            return parent::matches($document, $path);
        }
    };
    try {
        $files->write($file, $document);
        echo json_encode(['written' => true]);
    } finally {
        unlink($source);
    }
} elseif (in_array($mode, ['publish', 'delete', 'diagnose'], true)) {
    $files = new class($wait, $mode) extends DocumentFiles
    {
        public function __construct(private Closure $wait, private string $mode) {}

        public function publish(Document $document): void
        {
            parent::publish($document);
            ($this->wait)();
        }

        public function deleteKnown(Document $document): void
        {
            parent::deleteKnown($document);
            ($this->wait)();
        }

        public function matches(Document $document, string $path): bool
        {
            if ($this->mode === 'diagnose') {
                ($this->wait)();
            }

            return parent::matches($document, $path);
        }
    };
    $app->instance(DocumentFiles::class, $files);
    if ($mode === 'publish') {
        app(UploadDocument::class)->publish($project->user, $document);
    } elseif ($mode === 'delete') {
        app(DeleteDocument::class)->handle($project->user, $project, $document);
    } else {
        $status = Artisan::call('documents:diagnose', ['--project' => $project->id]);
        echo Artisan::output();
        exit($status);
    }
    echo json_encode(['completed' => true]);
} else {
    exit(2);
}
