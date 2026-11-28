<?php

namespace App\Http\Requests\Documents;

use App\Models\Document;
use App\Models\Project;
use App\Support\BibliographicMetadata;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class UpdateBibliographicMetadataRequest extends FormRequest
{
    public function authorize(): bool
    {
        $project = $this->route('project');
        $document = $this->route('document');
        abort_unless($project instanceof Project && $document instanceof Document && $document->project_id === $project->id, 404);
        Gate::authorize('updateBibliography', $document);

        return true;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        $rules = ['bibliographic_metadata' => ['present', 'nullable', 'array']];
        foreach (array_diff(array_keys($this->all()), ['bibliographic_metadata', '_token', '_method']) as $field) {
            $rules[$field] = ['missing'];
        }

        return $rules;
    }

    protected function passedValidation(): void
    {
        BibliographicMetadata::validate($this->input('bibliographic_metadata'));
    }
}
