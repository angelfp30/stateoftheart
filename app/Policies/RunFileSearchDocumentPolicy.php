<?php

namespace App\Policies;

use App\Models\RunFileSearch;
use App\Models\RunFileSearchDocument;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class RunFileSearchDocumentPolicy
{
    public function view(User $user, RunFileSearchDocument $document): Response
    {
        return (new RunFileSearchPolicy)->view($user, $document->preparation);
    }

    public function create(User $user, RunFileSearch $preparation): Response
    {
        $owner = (new RunFileSearchPolicy)->view($user, $preparation);

        return $owner->denied() ? $owner : Response::deny('Las asociaciones documentales son internas.');
    }

    public function update(User $user, RunFileSearchDocument $document): Response
    {
        $owner = $this->view($user, $document);

        return $owner->denied() ? $owner : Response::deny('Los campos operativos son internos.');
    }

    public function delete(User $user, RunFileSearchDocument $document): Response
    {
        return $this->update($user, $document);
    }
}
