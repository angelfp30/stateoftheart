<?php

namespace App\Policies;

use App\Models\FileSearchProviderControl;
use App\Models\User;

class FileSearchProviderControlPolicy
{
    public function viewAny(User $user): bool
    {
        return false;
    }

    public function view(User $user, FileSearchProviderControl $control): bool
    {
        return false;
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, FileSearchProviderControl $control): bool
    {
        return false;
    }

    public function delete(User $user, FileSearchProviderControl $control): bool
    {
        return false;
    }
}
