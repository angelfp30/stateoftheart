<?php

namespace App\Http\Requests\Documents;

use App\Models\Document;
use App\Models\Project;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

class StoreDocumentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $project = $this->route('project');
        abort_unless($project instanceof Project, 404);
        Gate::authorize('create', [Document::class, $project]);
        // A lost redirect can leave a prior upload receipt unread in the session.
        // Clear it before file validation too; preserve unrelated flash data.
        $flash = Inertia::pullFlashed($this);
        if (array_key_exists('documentUpload', $flash) || array_key_exists('documentUploadError', $flash)) {
            unset($flash['documentUpload'], $flash['documentUploadError'], $flash['toast']);
        }
        if ($flash !== []) {
            Inertia::flash($flash);
        }

        return true;
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        $rules = ['file' => ['required', 'file', 'max:'.(int) config('documents.max_file_size_kb'), 'mimetypes:application/pdf']];
        foreach (array_diff(array_keys($this->all()), ['file', '_token', '_method']) as $field) {
            $rules[$field] = ['missing'];
        }

        return $rules;
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'file.required' => 'Selecciona un único archivo PDF.',
            'file.file' => 'Selecciona un único archivo PDF.',
            'file.uploaded' => 'PHP no pudo recibir el archivo. Comprueba su tamaño e inténtalo de nuevo.',
            'file.min' => 'El PDF no puede estar vacío.',
            'file.max' => 'El archivo supera el tamaño máximo permitido.',
            'file.mimetypes' => 'El contenido del archivo debe ser un PDF.',
            '*.missing' => 'Este campo no está permitido en una carga individual.',
        ];
    }
}
