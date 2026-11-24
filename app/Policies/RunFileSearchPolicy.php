<?php

namespace App\Policies;

use App\Enums\AnalysisRunStatus;
use App\Models\AnalysisRun;
use App\Models\RunFileSearch;
use App\Models\User;
use App\Services\FileSearch\FileSearchSimulation;
use Illuminate\Auth\Access\Response;

class RunFileSearchPolicy
{
    public function view(User $user, RunFileSearch $preparation): Response
    {
        return (new AnalysisRunPolicy)->view($user, $preparation->run);
    }

    public function create(User $user, AnalysisRun $run): Response
    {
        $owner = (new AnalysisRunPolicy)->transition($user, $run);
        if ($owner->denied()) {
            return $owner;
        }

        return ($run->configuration_snapshot['schema_version'] ?? null) === 2 && $run->status === AnalysisRunStatus::Queued
            ? Response::allow() : Response::deny('Solo se admite preparación local de ejecuciones v2 en cola.');
    }

    public function update(User $user, RunFileSearch $preparation): Response
    {
        $owner = $this->view($user, $preparation);

        return $owner->denied() ? $owner : Response::deny('Los campos operativos son internos.');
    }

    public function delete(User $user, RunFileSearch $preparation): Response
    {
        return $this->update($user, $preparation);
    }

    public function prepare(User $user, RunFileSearch $preparation): Response
    {
        $owner = $this->view($user, $preparation);

        return $owner->denied() ? $owner : Response::deny('La coordinación remota todavía no está habilitada.');
    }

    public function resume(User $user, RunFileSearch $preparation): Response
    {
        return $this->prepare($user, $preparation);
    }

    public function cleanup(User $user, RunFileSearch $preparation): Response
    {
        $owner = $this->view($user, $preparation);
        if ($owner->denied()) {
            return $owner;
        }
        try {
            FileSearchSimulation::assertCleanupEnabled();
        } catch (\Throwable) {
            return Response::deny('La limpieza remota no está habilitada.');
        }

        return Response::allow();
    }
}
