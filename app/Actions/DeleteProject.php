<?php

namespace App\Actions;

use App\Enums\DocumentStatus;
use App\Enums\ProjectStatus;
use App\Exceptions\DocumentOperationFailed;
use App\Models\Project;
use App\Models\User;
use App\Services\Documents\DocumentFiles;
use App\Services\Documents\ProjectFileLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Throwable;

class DeleteProject
{
    public function __construct(private DeleteDocument $documents, private DocumentFiles $files, private ProjectFileLock $locks) {}

    public function handle(User $user, Project $project): bool
    {
        Gate::forUser($user)->authorize('delete', $project);

        return $this->locks->exclusive($project->id, function () use ($user, $project): bool {
            $current = DB::transaction(function () use ($user, $project): Project {
                $locked = Project::query()->whereKey($project->id)->lockForUpdate()->firstOrFail();
                Gate::forUser($user)->authorize('delete', $locked);
                if ($locked->analysisRuns()->exists()) {
                    throw new DocumentOperationFailed('analysis_references', 'El proyecto conserva ejecuciones de análisis y no puede eliminarse por ahora.');
                }
                if ($locked->documents()->where('status', DocumentStatus::Uploading->value)
                    ->where('upload_expires_at', '>', now()->format('Y-m-d H:i:sP'))->exists()) {
                    throw new DocumentOperationFailed('active_upload', 'Hay una reserva de carga vigente. Espera antes de eliminar el proyecto.');
                }
                if ($locked->status !== ProjectStatus::Deleting) {
                    $locked->transitionTo(ProjectStatus::Deleting);
                    $locked->save();
                }

                return $locked;
            });
            try {
                foreach ($current->documents()->orderBy('id')->limit(10)->get() as $document) {
                    $this->documents->handle($user, $current, $document, true);
                }
                if ($current->documents()->exists()) {
                    return false;
                }
                if ($this->files->projectHasFiles($current->id)) {
                    throw new DocumentOperationFailed('unreferenced_files', 'Quedan archivos sin correspondencia. El proyecto se conserva para revisión con documents:diagnose.');
                }
                DB::transaction(function () use ($current): void {
                    $locked = Project::query()->whereKey($current->id)->lockForUpdate()->firstOrFail();
                    if ($locked->documents()->exists()) {
                        throw new DocumentOperationFailed('documents_remaining', 'Quedan documentos pendientes.');
                    }
                    $locked->delete();
                });

                return true;
            } catch (Throwable $exception) {
                try {
                    if (! Project::query()->whereKey($current->id)->exists()) {
                        return true;
                    }
                    DB::transaction(function () use ($current): void {
                        $row = Project::query()->whereKey($current->id)->lockForUpdate()->first();
                        if ($row !== null && $row->status === ProjectStatus::Deleting) {
                            $row->transitionTo(ProjectStatus::DeletionFailed);
                            $row->save();
                        }
                    });
                } catch (Throwable) {
                }
                throw new DocumentOperationFailed('project_deletion_pending',
                    $exception instanceof DocumentOperationFailed ? $exception->getMessage()
                    : 'La eliminación del proyecto quedó pendiente. Actualiza y vuelve a intentarlo.', 503);
            }
        });
    }
}
