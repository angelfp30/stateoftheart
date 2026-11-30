<?php

namespace App\Actions;

use App\Http\Requests\Projects\StoreProjectRequest;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;

final class CreateProject
{
    /** @param array<string,mixed> $input */
    public function handle(User $owner, array $input): Project
    {
        $request = new StoreProjectRequest($input);
        $data = Validator::make($input, $request->rules(), $request->messages())->validate();

        return DB::transaction(function () use ($owner, $data): Project {
            $user = User::query()->whereKey($owner->id)->lockForUpdate()->firstOrFail();
            Gate::forUser($user)->authorize('create', Project::class);

            return $user->projects()->create($data);
        });
    }
}
