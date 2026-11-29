<?php

namespace App\Services\Products;

use App\Models\AnalysisRun;
use App\Models\User;
use App\Services\Analysis\ScientificFailure;
use App\Support\PrivateRuntimeDirectory;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/** Private local bundles. No HTTP, public URL or caller-supplied source/path. */
final class ScientificProducts
{
    /** @return array<string,mixed> */
    public function generate(User $owner, AnalysisRun $run, bool $regenerate = false): array
    {
        Gate::forUser($owner)->authorize('view', $run->fresh());

        return $this->locked($run, function () use ($owner, $run, $regenerate) {
            $data = app(ScientificProductData::class)->build($owner, $run);
            $source = $this->source($data);
            $directory = $run->id.'/'.$source;
            $disk = Storage::disk('scientific_products');
            if (! $regenerate && $disk->exists($directory.'/manifest.enc')) {
                return $this->verify($data, $directory);
            }
            $generation = (string) Str::uuid();
            $prefix = $directory.'/'.$generation;
            $disk->makeDirectory($prefix);
            $renderer = app(ScientificProductRenderer::class);
            $disk->put($prefix.'/reports.json', json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            $disk->put($prefix.'/reports.html', $renderer->html($data));
            $names = ['reports.json', 'reports.html'];
            if ($data['docx_available']) {
                $renderer->docx($data, $disk->path($prefix.'/state-of-the-art.docx'));
                // The writer bypasses Flysystem; apply private visibility only to this new owned file.
                if (! $disk->setVisibility($prefix.'/state-of-the-art.docx', 'private')) {
                    throw new ScientificFailure('product_visibility_failed');
                }
                $names[] = 'state-of-the-art.docx';
            }
            $files = [];
            foreach ($names as $name) {
                $bytes = $disk->get($prefix.'/'.$name);
                $files[$name] = ['path' => $prefix.'/'.$name, 'sha256' => hash('sha256', $bytes), 'bytes' => strlen($bytes)];
            }
            // Authenticate the artifact hashes with Laravel's application key; publish last under the run lock.
            $manifest = ['run_id' => $run->id, 'source_sha256' => $source, 'generation' => $generation,
                'availability' => $data['availability'], 'files' => $files];
            // Recheck ownership and source before publishing a reusable bundle.
            if ($this->source(app(ScientificProductData::class)->build($owner, $run)) !== $source) {
                throw new ScientificFailure('product_source_changed');
            }
            // A foreign-owned manifest cannot be chmod'ed after an in-place put.
            // Publish a new private inode under the same run lock; old bundles stay intact on failure.
            $pending = $prefix.'/manifest.pending';
            if (! $disk->put($pending, Crypt::encryptString(json_encode($manifest, JSON_THROW_ON_ERROR)))
                || ! $disk->move($pending, $directory.'/manifest.enc')) {
                throw new ScientificFailure('product_publication_failed');
            }

            return $this->verify($data, $directory);
        });
    }

    public function read(User $owner, AnalysisRun $run, string $name): string
    {
        if (! in_array($name, ['reports.json', 'reports.html', 'state-of-the-art.docx'], true)) {
            throw new ScientificFailure('product_kind');
        }

        Gate::forUser($owner)->authorize('view', $run->fresh());

        return $this->locked($run, function () use ($owner, $run, $name) {
            $data = app(ScientificProductData::class)->build($owner, $run);
            $manifest = $this->verify($data, $run->id.'/'.$this->source($data));
            $file = $manifest['files'][$name] ?? throw new ScientificFailure('product_unavailable');

            return Storage::disk('scientific_products')->get($file['path']);
        });
    }

    /** @param array<string,mixed> $data */
    private function source(array $data): string
    {
        return hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
    }

    /** @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    private function verify(array $data, string $directory): array
    {
        $disk = Storage::disk('scientific_products');
        $manifest = json_decode(Crypt::decryptString($disk->get($directory.'/manifest.enc')), true, 512, JSON_THROW_ON_ERROR);
        if ($manifest['run_id'] !== $data['run_id'] || $manifest['source_sha256'] !== $this->source($data)
            || ! Str::isUuid($manifest['generation'])) {
            throw new ScientificFailure('product_manifest_identity');
        }
        $names = ['reports.json', 'reports.html'];
        if ($data['docx_available']) {
            $names[] = 'state-of-the-art.docx';
        }
        if (array_keys($manifest['files']) !== $names) {
            throw new ScientificFailure('product_manifest_files');
        }
        foreach ($manifest['files'] as $name => $file) {
            if ($file['path'] !== $directory.'/'.$manifest['generation'].'/'.$name) {
                throw new ScientificFailure('product_path');
            }
            $bytes = $disk->get($file['path']);
            if (strlen($bytes) !== $file['bytes'] || ! hash_equals($file['sha256'], hash('sha256', $bytes))) {
                throw new ScientificFailure('product_integrity');
            }
        }
        if (json_decode($disk->get($manifest['files']['reports.json']['path']), true, 512, JSON_THROW_ON_ERROR) !== $data) {
            throw new ScientificFailure('product_source_integrity');
        }

        return $manifest;
    }

    private function locked(AnalysisRun $run, \Closure $action): mixed
    {
        $disk = Storage::disk('scientific_products');
        PrivateRuntimeDirectory::ensure($disk, 'locks');
        $handle = fopen($disk->path('locks/'.$run->id.'.lock'), 'c');
        if ($handle === false || ! flock($handle, LOCK_EX)) {
            throw new RuntimeException('Cannot lock scientific products.');
        }
        try {
            return $action();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
