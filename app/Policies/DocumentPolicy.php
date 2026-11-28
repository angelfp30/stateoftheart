<?php

namespace App\Policies;

use App\Enums\DocumentStatus;
use App\Enums\ProjectStatus;
use App\Models\Document;
use App\Models\Project;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class DocumentPolicy
{
    public function view(User $user, Document $document): Response
    {
        return (new ProjectPolicy)->view($user, $document->project);
    }

    public function create(User $user, Project $project): Response
    {
        return (new ProjectPolicy)->uploadDocument($user, $project);
    }

    public function download(User $user, Document $document): Response
    {
        $owner = $this->view($user, $document);
        if ($owner->denied()) {
            return $owner;
        }

        return $document->status === DocumentStatus::Stored && $document->project->status === ProjectStatus::Draft ? Response::allow() : Response::deny('El archivo no está disponible.');
    }

    public function delete(User $user, Document $document): Response
    {
        return $this->view($user, $document);
    }

    public function updateBibliography(User $user, Document $document): Response
    {
        $owner = $this->view($user, $document);
        if ($owner->denied()) {
            return $owner;
        }

        return $document->status === DocumentStatus::Stored && $document->project->status === ProjectStatus::Draft
            ? Response::allow() : Response::deny('El documento no está disponible para edición.');
    }

    public function update(User $user, Document $document): Response
    {
        $owner = $this->view($user, $document);

        return $owner->denied() ? $owner : Response::deny('El contenido del documento no se reemplaza.');
    }
}
