<?php

namespace App\Http\Requests\Projects;

use App\Models\Project;
use Illuminate\Support\Facades\Gate;

class UpdateProjectRequest extends StoreProjectRequest
{
    public function authorize(): bool
    {
        $project = $this->route('project');
        if (! $project instanceof Project) {
            abort(404);
        }
        Gate::authorize('update', $project);

        return true;
    }
}
