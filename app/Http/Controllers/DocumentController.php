<?php

namespace App\Http\Controllers;

use App\Actions\UploadDocument;
use App\Exceptions\UnconfirmedDocumentUpload;
use App\Http\Requests\Documents\StoreDocumentRequest;
use App\Models\Project;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Inertia\Inertia;

class DocumentController extends Controller
{
    public function store(StoreDocumentRequest $request, Project $project, UploadDocument $upload): RedirectResponse
    {
        $file = $request->file('file');
        abort_unless($file instanceof UploadedFile, 422);
        // Correlates this response only; never used for authorization or reservations.
        $attempt = $request->header('X-Document-Upload-Attempt');
        try {
            $document = $upload->handle($request->user(), $project, $file);
        } catch (UnconfirmedDocumentUpload $exception) {
            if (is_string($attempt) && Str::isUuid($attempt)) {
                Inertia::flash('documentUploadError', ['attempt' => $attempt, 'kind' => 'unconfirmed']);
            }
            throw $exception;
        }
        if (is_string($attempt) && Str::isUuid($attempt)) {
            Inertia::flash('documentUpload', [
                'attempt' => $attempt,
                'project_id' => $project->id,
                'document_id' => $document->id,
                'status' => $document->status->value,
            ]);
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => 'PDF almacenado correctamente. La procesabilidad con Gemini todavía no se ha comprobado.']);

        return to_route('projects.show', $project);
    }
}
