<?php

namespace App\Policies;

use App\Models\FileSearchOperation;
use App\Models\RunFileSearch;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class FileSearchOperationPolicy
{
    public function view(User $user, FileSearchOperation $operation): Response
    {
        return (new RunFileSearchPolicy)->view($user, $operation->preparation);
    }

    public function create(User $user, RunFileSearch $preparation): Response
    {
        $owner = (new RunFileSearchPolicy)->view($user, $preparation);

        return $owner->denied() ? $owner : Response::deny('El diario solo admite escrituras internas.');
    }

    public function update(User $user, FileSearchOperation $operation): Response
    {
        $owner = $this->view($user, $operation);

        return $owner->denied() ? $owner : Response::deny('El diario es inmutable.');
    }

    public function delete(User $user, FileSearchOperation $operation): Response
    {
        return $this->update($user, $operation);
    }
}
