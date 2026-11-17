<?php

use App\Actions\DownloadDocument;
use App\Models\Document;
use App\Models\Project;
use App\Services\Documents\DocumentFiles;
use App\Support\TestingDatabaseGuard;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\UploadedFile;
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
} else {
    exit(2);
}
