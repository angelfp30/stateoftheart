<?php

namespace App\Services\Documents;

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
            && preg_match('~^projects/'.preg_quote((string) $document->project_id, '~').'/[0-9a-f-]{36}\.pdf$~D', $document->private_path) === 1;
    }

    public function temporary(Document $document): string
    {
        $this->assertManaged($document);

        return $document->private_path.'.part';
    }

    public function assertManaged(Document $document): void
    {
        if (! $this->managed($document)) {
            throw new RuntimeException('Unmanaged document location.');
        }
    }

    public function finalExists(Document $document): bool
    {
        $this->assertManaged($document);

        return $this->disk()->exists($document->private_path);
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

    public function write(UploadedFile $file, Document $document): void
    {
        $stream = fopen($file->getPathname(), 'rb');
        if ($stream === false) {
            throw new RuntimeException('Unreadable upload.');
        }
        try {
            if (! $this->disk()->put($this->temporary($document), $stream)
                || ! $this->matches($document, $this->temporary($document))) {
                throw new RuntimeException('Upload integrity verification failed.');
            }
        } finally {
            fclose($stream);
        }
    }

    public function publish(Document $document): void
    {
        $this->assertManaged($document);
        if ($this->finalExists($document)
            || ! $this->disk()->move($this->temporary($document), $document->private_path)) {
            throw new RuntimeException('Document publication failed.');
        }
    }

    public function cleanTemporary(Document $document): bool
    {
        $path = $this->temporary($document);

        try {
            return $this->disk()->delete($path) && ! $this->disk()->exists($path);
        } catch (Throwable) {
            return false;
        }
    }
}
