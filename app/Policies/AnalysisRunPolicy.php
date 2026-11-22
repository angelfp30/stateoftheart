<?php

namespace App\Policies;

use App\Models\AnalysisRun;
use App\Models\Project;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class AnalysisRunPolicy
{
    public function create(User $user, Project $project): Response
    {
        return (new ProjectPolicy)->update($user, $project);
    }

    public function view(User $user, AnalysisRun $run): Response
    {
        return (new ProjectPolicy)->view($user, $run->project);
    }

    public function transition(User $user, AnalysisRun $run): Response
    {
        return (new ProjectPolicy)->update($user, $run->project);
    }

    public function update(User $user, AnalysisRun $run): Response
    {
        $owner = $this->view($user, $run);

        return $owner->denied() ? $owner : Response::deny('Los insumos del análisis son inmutables.');
    }

    public function delete(User $user, AnalysisRun $run): Response
    {
        $owner = $this->view($user, $run);

        return $owner->denied() ? $owner : Response::deny('La eliminación de ejecuciones no está habilitada.');
    }
}
