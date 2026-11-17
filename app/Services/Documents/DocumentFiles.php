<?php

namespace App\Services\Documents;

use App\Enums\DocumentStatus;
use App\Enums\ProjectStatus;
use App\Exceptions\DocumentOperationFailed;
use App\Models\Document;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class DocumentFiles
{
    public function disk(): FilesystemAdapter
    {
        return Storage::disk('documents');
    }

    public function managed(Document $document): bool
    {
        return $document->storage_disk === 'documents'
            && preg_match('~^projects/'.preg_quote((string) $document->project_id, '~').'/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\.pdf$~D', $document->private_path) === 1;
    }

    public function temporary(Document $document): string
    {
        $this->assertManaged($document);

        return $document->private_path.'.part';
    }

    public function assertManaged(Document $document): void
    {
        if (! $this->managed($document)) {
            $this->unsafe();
        }
        $this->assertLocation($document->private_path);
        $this->assertLocation($document->private_path.'.part');
    }

    public function assertLocation(string $path): void
    {
        $root = rtrim($this->disk()->path(''), '/\\');
        $realRoot = realpath($root);
        if ($realRoot === false || ! is_readable($root) || is_link($root)) {
            $this->unsafe();
        }
        $parts = explode('/', $path);
        $candidate = $root;
        foreach ($parts as $part) {
            if ($part === '' || $part === '.' || $part === '..' || str_contains($part, '\\')) {
                $this->unsafe();
            }
            $candidate .= DIRECTORY_SEPARATOR.$part;
            if (is_link($candidate)) {
                $this->unsafe();
            }
            if (file_exists($candidate)) {
                $resolved = realpath($candidate);
                if ($resolved === false || ! str_starts_with(strtolower($resolved), strtolower($realRoot.DIRECTORY_SEPARATOR))) {
                    $this->unsafe();
                }
            }
        }
    }

    private function unsafe(): never
    {
        throw new DocumentOperationFailed('unsafe_location', 'La ubicación privada no puede verificarse. Se conserva el recurso para revisión.');
    }

    public function finalExists(Document $document): bool
    {
        $this->assertManaged($document);

        return $this->disk()->exists($document->private_path);
    }

    /** @return resource */
    public function verifiedStream(Document $document): mixed
    {
        $this->assertManaged($document);
        if (! $this->finalExists($document)) {
            throw new DocumentOperationFailed('file_missing', 'El PDF no está disponible en el almacenamiento privado.', 404);
        }
        $stream = $this->disk()->readStream($document->private_path);
        if (! is_resource($stream)) {
            throw new DocumentOperationFailed('storage_unavailable', 'No se pudo leer el PDF. Puedes reintentar.', 503);
        }
        try {
            $stat = fstat($stream);
            $hash = hash_init('sha256');
            $bytes = ($stat !== false && $stat['size'] === $document->size)
                ? hash_update_stream($hash, $stream, $document->size + 1) : false;
            if ($bytes !== $document->size || ! hash_equals($document->sha256, hash_final($hash)) || ! rewind($stream)) {
                throw new DocumentOperationFailed('integrity_mismatch', 'El archivo no coincide con su registro. Se conserva para revisión.');
            }

            return $stream;
        } catch (Throwable $exception) {
            fclose($stream);
            throw $exception;
        }
    }

    public function matches(Document $document, string $path): bool
    {
        $this->assertManaged($document);
        if (! in_array($path, [$document->private_path, $this->temporary($document)], true)
            || $document->size > (int) config('documents.max_file_size_kb') * 1024
            || $this->disk()->size($path) !== $document->size) {
            return false;
        }
        $stream = $this->disk()->readStream($path);
        if (! is_resource($stream)) {
            return false;
        }
        try {
            $hash = hash_init('sha256');
            $bytes = hash_update_stream($hash, $stream, $document->size + 1);

            return $bytes === $document->size && hash_equals($document->sha256, hash_final($hash));
        } finally {
            fclose($stream);
        }
    }

    private function assertReservation(Document $reservation): void
    {
        $current = Document::query()->with('project')->find($reservation->id);
        if ($current === null || $current->project->status !== ProjectStatus::Draft
            || $current->status !== DocumentStatus::Uploading || $current->hasExpiredUploadReservation()
            || $current->upload_token === null || $current->upload_token !== $reservation->upload_token
            || $current->private_path !== $reservation->private_path) {
            throw new RuntimeException('Inactive upload reservation.');
        }
    }

    public function write(UploadedFile $file, Document $document): void
    {
        app(ProjectFileLock::class)->exclusive($document->project_id, function () use ($file, $document): void {
            $this->assertReservation($document);
            $this->assertManaged($document);
            $stream = fopen($file->getPathname(), 'rb');
            if ($stream === false) {
                throw new RuntimeException('Unreadable upload.');
            }
            try {
                if (! $this->disk()->put($this->temporary($document), $stream) || ! $this->matches($document, $this->temporary($document))) {
                    throw new RuntimeException('Upload integrity verification failed.');
                }
            } finally {
                fclose($stream);
            }
        });
    }

    public function publish(Document $document): void
    {
        app(ProjectFileLock::class)->exclusive($document->project_id, function () use ($document): void {
            $this->assertReservation($document);
            $this->assertManaged($document);
            if ($this->finalExists($document) || ! $this->disk()->move($this->temporary($document), $document->private_path)) {
                throw new RuntimeException('Document publication failed.');
            }
        });
    }

    public function cleanTemporary(Document $document): bool
    {
        try {
            return app(ProjectFileLock::class)->exclusive($document->project_id, function () use ($document): bool {
                $path = $this->temporary($document);

                return $this->disk()->delete($path) && ! $this->disk()->exists($path);
            });
        } catch (Throwable) {
            return false;
        }
    }

    public function deleteKnown(Document $document): void
    {
        app(ProjectFileLock::class)->exclusive($document->project_id, function () use ($document): void {
            $current = Document::query()->find($document->id);
            if ($current === null || $current->status !== DocumentStatus::Deleting
                || $current->private_path !== $document->private_path || $current->sha256 !== $document->sha256) {
                throw new DocumentOperationFailed('intent_unconfirmed', 'La identidad o intención de borrado no puede confirmarse.');
            }
            $this->assertManaged($document);
            if ($this->finalExists($document)) {
                fclose($this->verifiedStream($document));
            }
            foreach ([$document->private_path, $this->temporary($document)] as $path) {
                $this->assertLocation($path);
                if ($this->disk()->exists($path) && ! $this->disk()->delete($path)) {
                    throw new RuntimeException('Private deletion failed.');
                }
                if ($this->disk()->exists($path)) {
                    throw new RuntimeException('Private deletion not confirmed.');
                }
            }
        });
    }

    public function projectHasFiles(int $project): bool
    {
        $prefix = 'projects/'.$project;
        $this->assertLocation($prefix);

        return $this->disk()->allFiles($prefix) !== [] || $this->disk()->directories($prefix) !== [];
    }
}
