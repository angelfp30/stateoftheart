<?php

use App\Models\AnalysisRun;
use App\Models\User;
use App\Services\Products\ScientificProductData;
use App\Services\Products\ScientificProductRenderer;
use App\Services\Products\ScientificProducts;
use Illuminate\Filesystem\LocalFilesystemAdapter;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\UnableToMoveFile;
use League\Flysystem\UnableToSetVisibility;
use Tests\TestCase;

pest()->extend(TestCase::class);

/** Attribute denial is injected here; only the Ubuntu probe certifies actual cross-UID behavior. */
class ProtectedProductPublicationDisk extends LocalFilesystemAdapter
{
    public ?string $foreignManifest = null;

    public bool $denyPublication = false;

    public function put($path, $contents, $options = [])
    {
        if ($path === $this->foreignManifest) {
            throw UnableToSetVisibility::atLocation($path, 'synthetic foreign inode');
        }

        return parent::put($path, $contents, $options);
    }

    public function makeDirectory($path)
    {
        if ($path === 'locks' && $this->directoryExists($path)) {
            throw UnableToSetVisibility::atLocation($path, 'synthetic foreign directory');
        }

        return parent::makeDirectory($path);
    }

    public function move($from, $to)
    {
        if ($this->denyPublication) {
            throw UnableToMoveFile::because('synthetic publication failure', $from, $to);
        }

        return parent::move($from, $to);
    }
}

function privateProductPublicationFixture(bool $docx = false): array
{
    $original = Storage::fake('scientific_products', [...config('filesystems.disks.scientific_products'), 'throw' => true]);
    $disk = new ProtectedProductPublicationDisk($original->getDriver(), $original->getAdapter(), $original->getConfig());
    Storage::set('scientific_products', $disk);
    Gate::shouldReceive('forUser')->andReturnSelf();
    Gate::shouldReceive('authorize')->with('view', null)->andReturnTrue();
    app()->instance(ScientificProductData::class, new class($docx)
    {
        public function __construct(private bool $docx) {}

        public function build($owner, $run): array
        {
            return ['run_id' => $run->id, 'availability' => 'partial', 'docx_available' => $this->docx,
                ...($this->docx ? ['topic' => 'Synthetic', 'notice' => 'Synthetic',
                    'writing' => ['writing_blocks' => [['content' => 'Synthetic', 'block_type' => 'paragraph']]],
                    'references' => []] : [])];
        }
    });
    app()->instance(ScientificProductRenderer::class, new class
    {
        public function docx(array $data, string $path): void
        {
            (new ScientificProductRenderer)->docx($data, $path);
        }

        public function html(array $data): string
        {
            return '<p>synthetic private product</p>';
        }
    });
    $run = (new AnalysisRun)->forceFill(['id' => 812]);
    $owner = new User;
    $products = app(ScientificProducts::class);
    $manifest = $products->generate($owner, $run);
    $disk->foreignManifest = $run->id.'/'.$manifest['source_sha256'].'/manifest.enc';

    return [$products, $disk, $run, $owner, $manifest];
}

test('private products regenerate through a new manifest inode without foreign chmod operations', function () {
    [$products, $disk, $run, $owner, $first] = privateProductPublicationFixture();
    $before = $products->read($owner, $run, 'reports.json');
    expect($products->generate($owner, $run))->toBe($first);
    $next = $products->generate($owner, $run, regenerate: true);
    expect($next['generation'])->not->toBe($first['generation']);
    expect($next['source_sha256'])->toBe($first['source_sha256']);
    expect($products->read($owner, $run, 'reports.json'))->toBe($before);
    expect($disk->exists($run->id.'/'.$next['source_sha256'].'/'.$next['generation'].'/manifest.pending'))->toBeFalse();
    foreach ($first['files'] as $file) {
        expect(hash('sha256', $disk->get($file['path'])))->toBe($file['sha256']);
    }
});

test('failed private manifest publication propagates and leaves the previous bundle readable', function () {
    [$products, $disk, $run, $owner, $first] = privateProductPublicationFixture();
    $before = $disk->get($disk->foreignManifest);
    $disk->denyPublication = true;
    expect(fn () => $products->generate($owner, $run, regenerate: true))->toThrow(UnableToMoveFile::class);
    expect($disk->get($disk->foreignManifest))->toBe($before);
    expect($products->generate($owner, $run))->toBe($first);
    expect($products->read($owner, $run, 'reports.json'))->not->toBeEmpty();
});

test('new DOCX writer output is private and verified before manifest publication', function () {
    [$products, $disk, $run, $owner, $manifest] = privateProductPublicationFixture(true);
    $bytes = $products->read($owner, $run, 'state-of-the-art.docx');
    expect(str_starts_with($bytes, 'PK'))->toBeTrue();
    expect(hash('sha256', $bytes))->toBe($manifest['files']['state-of-the-art.docx']['sha256']);
    if (PHP_OS_FAMILY === 'Linux') {
        expect(fileperms($disk->path($manifest['files']['state-of-the-art.docx']['path'])) & 0777)->toBe(0660);
    }
});
