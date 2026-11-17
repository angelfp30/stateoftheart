<?php

namespace App\Actions;

use App\Models\Document;
use App\Models\Project;
use App\Models\User;
use App\Services\Documents\DocumentFiles;
use App\Services\Documents\PrivateDocumentStream;
use App\Services\Documents\ProjectFileLock;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class DownloadDocument
{
    public function __construct(private DocumentFiles $files, private ProjectFileLock $locks) {}

    public function handle(User $user, Project $project, Document $document): StreamedResponse
    {
        Gate::forUser($user)->authorize('view', $project);
        abort_unless($document->project_id === $project->id, 404);
        Gate::forUser($user)->authorize('download', $document);
        $lease = $this->locks->acquire($project->id, false);
        try {
            $current = $project->documents()->whereKey($document->id)->firstOrFail();
            $current->setRelation('project', $project->fresh() ?? $project);
            Gate::forUser($user)->authorize('download', $current);
            $stream = $this->files->verifiedStream($current);
            $download = new PrivateDocumentStream($stream, $lease);

            return response()->streamDownload(fn () => $download->send(), $current->original_name, [
                'Content-Type' => 'application/pdf', 'Content-Length' => (string) $current->size,
                'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
            ]);
        } catch (Throwable $exception) {
            $lease->release();
            throw $exception;
        }
    }
}
