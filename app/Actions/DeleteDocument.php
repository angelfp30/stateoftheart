<?php

namespace App\Actions;

use App\Enums\DocumentStatus;
use App\Enums\ProjectStatus;
use App\Exceptions\DocumentOperationFailed;
use App\Models\Document;
use App\Models\Project;
use App\Models\User;
use App\Services\Documents\DocumentFiles;
use App\Services\Documents\ProjectFileLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Throwable;

class DeleteDocument
{
    public function __construct(private DocumentFiles $files, private ProjectFileLock $locks) {}

    public function handle(User $user, Project $project, Document $document, bool $projectRemoval = false): void
    {
        Gate::forUser($user)->authorize('view', $project);
        abort_unless($document->project_id === $project->id, 404);
        $this->locks->exclusive($project->id, function () use ($user, $project, $document, $projectRemoval): void {
            // Retention is checked under the same locks as run creation, before any mutation.
            $current = DB::transaction(function () use ($user, $project, $document, $projectRemoval): ?Document {
                $locked = Project::query()->whereKey($project->id)->lockForUpdate()->firstOrFail();
                Gate::forUser($user)->authorize('delete', $locked);
                if (! $projectRemoval && $locked->status !== ProjectStatus::Draft) {
                    throw new DocumentOperationFailed('project_deleting', 'Continúa la eliminación desde el proyecto.');
                }
                $row = $locked->documents()->whereKey($document->id)->lockForUpdate()->first();
                if ($row === null) {
                    return null;
                }
                Gate::forUser($user)->authorize('delete', $row);
                if ($row->runDocuments()->exists()) {
                    throw new DocumentOperationFailed('analysis_references', 'El documento conserva referencias de análisis y no puede eliminarse por ahora.');
                }
                if ($row->status === DocumentStatus::Uploading && ! $row->hasExpiredUploadReservation()) {
                    throw new DocumentOperationFailed('active_upload', 'Existe una reserva de carga vigente. Espera antes de eliminar.');
                }
                $this->files->assertManaged($row);
                if ($row->status !== DocumentStatus::Deleting) {
                    $row->transitionTo(DocumentStatus::Deleting);
                }
                $row->error_code = null;
                $row->save();

                return $row;
            });
            if ($current === null) {
                return;
            }
            try {
                // Only a confirmed, current deletion intent can remove bytes.
                $confirmed = Document::query()->find($current->id);
                if ($confirmed === null) {
                    return;
                }
                if ($confirmed->status !== DocumentStatus::Deleting || $confirmed->private_path !== $current->private_path
                    || $confirmed->sha256 !== $current->sha256) {
                    throw new DocumentOperationFailed('intent_unconfirmed', 'No se pudo confirmar la intención de eliminación. Actualiza y reintenta.');
                }
                $this->files->deleteKnown($confirmed);
                DB::transaction(function () use ($current): void {
                    Project::query()->whereKey($current->project_id)->lockForUpdate()->firstOrFail();
                    $row = Document::query()->whereKey($current->id)->lockForUpdate()->first();
                    if ($row === null) {
                        return;
                    }
                    if ($row->status !== DocumentStatus::Deleting || $row->private_path !== $current->private_path || $row->sha256 !== $current->sha256) {
                        throw new DocumentOperationFailed('identity_changed', 'El registro cambió. Se conserva para revisión.');
                    }
                    $row->delete();
                });
            } catch (Throwable $exception) {
                // A commit acknowledgement may have been lost after the row was deleted.
                try {
                    $remaining = Document::query()->find($current->id);
                    if ($remaining === null) {
                        return;
                    }
                    DB::transaction(function () use ($current, $exception): void {
                        Project::query()->whereKey($current->project_id)->lockForUpdate()->firstOrFail();
                        $row = Document::query()->whereKey($current->id)->lockForUpdate()->first();
                        if ($row !== null && $row->status === DocumentStatus::Deleting && $row->private_path === $current->private_path && $row->sha256 === $current->sha256) {
                            $row->transitionTo(DocumentStatus::DeletionFailed);
                            $row->error_code = $exception instanceof DocumentOperationFailed ? $exception->reason : 'delete_cleanup_pending';
                            $row->save();
                        }
                    });
                } catch (Throwable) { /* Preserve the existing intent on uncertain database state. */
                }
                throw new DocumentOperationFailed('deletion_pending',
                    $exception instanceof DocumentOperationFailed ? $exception->getMessage()
                    : 'La eliminación no pudo completarse o confirmarse. Se conserva pendiente; actualiza y reintenta.', 503);
            }
        });
    }
}
