<?php

namespace App\Http\Controllers;

use App\Actions\UploadDocument;
use App\Http\Requests\Documents\StoreDocumentRequest;
use App\Models\Project;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\UploadedFile;
use Inertia\Inertia;

class DocumentController extends Controller
{
    public function store(StoreDocumentRequest $request, Project $project, UploadDocument $upload): RedirectResponse
    {
        $file = $request->file('file');
        abort_unless($file instanceof UploadedFile, 422);
        $upload->handle($request->user(), $project, $file);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'PDF almacenado correctamente. La procesabilidad con Gemini todavía no se ha comprobado.']);

        return to_route('projects.show', $project);
    }
}
