<?php

namespace App\Actions;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DeleteAccount
{
    public function handle(User $user): void
    {
        DB::transaction(function () use ($user): void {
            $lockedUser = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            if ($lockedUser->projects()->exists()) {
                throw ValidationException::withMessages([
                    'projects' => 'No puedes eliminar tu cuenta mientras conserve proyectos. Elimina primero tus proyectos y vuelve a intentarlo.',
                ]);
            }
            $lockedUser->delete();
        });
    }
}
