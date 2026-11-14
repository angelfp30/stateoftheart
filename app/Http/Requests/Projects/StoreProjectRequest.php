<?php

namespace App\Http\Requests\Projects;

use App\Models\Project;
use Illuminate\Foundation\Http\FormRequest;

class StoreProjectRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Project::class) ?? false;
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        $rules = [
            'title' => ['required', 'string', 'max:255', 'regex:/\S/u'],
            'research_topic' => ['nullable', 'string', 'max:10000'],
        ];

        foreach (array_diff(array_keys($this->all()), ['title', 'research_topic', '_token', '_method']) as $field) {
            $rules[$field] = ['missing'];
        }

        return $rules;
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'title.required' => 'Escribe un título para el proyecto.',
            'title.string' => 'El título debe ser texto.',
            'title.max' => 'El título no puede superar los 255 caracteres.',
            'title.regex' => 'El título no puede contener únicamente espacios.',
            'research_topic.string' => 'El tema de investigación debe ser texto.',
            'research_topic.max' => 'El tema no puede superar los 10 000 caracteres.',
            '*.missing' => 'Este campo no está permitido.',
        ];
    }
}
