<?php

namespace App\Actions;

use App\Models\Document;
use App\Models\Project;
use App\Models\User;
use App\Services\Documents\ProjectFileLock;
use App\Support\BibliographicMetadata;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class UpdateDocumentBibliography
{
    public function handle(User $owner, Project $project, Document $document, mixed $input): void
    {
        $metadata = BibliographicMetadata::validate($input);
        app(ProjectFileLock::class)->exclusive($project->id, fn () => DB::transaction(function () use ($owner, $project, $document, $metadata): void {
            $current = Project::query()->whereKey($project->id)->lockForUpdate()->firstOrFail();
            Gate::forUser($owner)->authorize('view', $current);
            $locked = $current->documents()->whereKey($document->id)->lockForUpdate()->firstOrFail();
            Gate::forUser($owner)->authorize('updateBibliography', $locked);
            $locked->bibliographic_metadata = $metadata;
            $locked->save();
        }));
    }
}
