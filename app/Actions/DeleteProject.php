<?php

namespace App\Actions;

use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class DeleteProject
{
    public function handle(User $user, Project $project): void
    {
        DB::transaction(function () use ($user, $project): void {
            $lockedProject = Project::query()->whereKey($project->getKey())->lockForUpdate()->firstOrFail();
            Gate::forUser($user)->authorize('delete', $lockedProject);

            if ($lockedProject->documents()->exists()) {
                throw ValidationException::withMessages([
                    'project' => 'No se puede eliminar este proyecto porque tiene documentos asociados. La eliminación segura de esos documentos todavía no está disponible.',
                ]);
            }

            $lockedProject->delete();
        });
    }
}
