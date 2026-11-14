<?php

namespace App\Policies;

use App\Enums\ProjectStatus;
use App\Models\Project;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class ProjectPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function view(User $user, Project $project): Response
    {
        return $project->user_id === $user->id ? Response::allow() : Response::denyAsNotFound();
    }

    public function update(User $user, Project $project): Response
    {
        $owner = $this->view($user, $project);
        if ($owner->denied()) {
            return $owner;
        }

        return $project->status === ProjectStatus::Draft ? Response::allow() : Response::deny('El proyecto está en eliminación.');
    }

    public function delete(User $user, Project $project): Response
    {
        return $this->view($user, $project);
    }

    public function uploadDocument(User $user, Project $project): Response
    {
        return $this->update($user, $project);
    }
}
