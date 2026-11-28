<?php

namespace App\Http\Controllers;

use App\Actions\DeleteDocument;
use App\Actions\DownloadDocument;
use App\Actions\UploadDocument;
use App\Exceptions\DocumentOperationFailed;
use App\Exceptions\ProjectFilesBusy;
use App\Exceptions\UnconfirmedDocumentUpload;
use App\Http\Requests\Documents\StoreDocumentRequest;
use App\Http\Requests\Documents\UpdateBibliographicMetadataRequest;
use App\Models\Document;
use App\Models\Project;
use App\Services\Documents\ProjectFileLock;
use App\Support\BibliographicMetadata;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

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

    public function download(Request $request, Project $project, Document $document, DownloadDocument $download): StreamedResponse|JsonResponse
    {
        try {
            return $download->handle($request->user(), $project, $document);
        } catch (ProjectFilesBusy $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        } catch (DocumentOperationFailed $exception) {
            return response()->json(['message' => $exception->getMessage()], $exception->httpStatus);
        } catch (AuthorizationException $exception) {
            return response()->json(['message' => 'El archivo no está disponible.'], $exception->status() ?? 403);
        } catch (ModelNotFoundException) {
            return response()->json(['message' => 'No se encontró el recurso.'], 404);
        } catch (Throwable) {
            return response()->json(['message' => 'No se pudo preparar la descarga privada. Puedes reintentar.'], 503);
        }
    }

    public function updateBibliography(UpdateBibliographicMetadataRequest $request, Project $project, Document $document, ProjectFileLock $locks): RedirectResponse
    {
        $metadata = BibliographicMetadata::validate($request->input('bibliographic_metadata'));
        try {
            $locks->exclusive($project->id, fn () => DB::transaction(function () use ($project, $document, $metadata): void {
                $current = Project::query()->whereKey($project->id)->lockForUpdate()->firstOrFail();
                Gate::authorize('view', $current);
                $locked = $current->documents()->whereKey($document->id)->lockForUpdate()->firstOrFail();
                Gate::authorize('updateBibliography', $locked);
                $locked->bibliographic_metadata = $metadata;
                $locked->save();
            }));
        } catch (ProjectFilesBusy $exception) {
            throw ValidationException::withMessages(['bibliographic_metadata' => $exception->getMessage()]);
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Metadatos guardados. Se utilizarán en futuras ejecuciones.']);

        return to_route('projects.show', $project);
    }

    public function destroy(Request $request, Project $project, Document $document, DeleteDocument $delete): RedirectResponse
    {
        Gate::authorize('view', $project);
        abort_unless($document->project_id === $project->id, 404);
        Gate::authorize('delete', $document);
        $request->validate(['confirmed' => ['required', 'accepted']]);
        try {
            $delete->handle($request->user(), $project, $document);
        } catch (ProjectFilesBusy|DocumentOperationFailed $exception) {
            throw ValidationException::withMessages(['document' => $exception->getMessage()]);
        } catch (AuthorizationException|ModelNotFoundException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw ValidationException::withMessages(['document' => 'No se pudo confirmar la eliminación. Actualiza el listado antes de reintentar.']);
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Documento eliminado definitivamente.']);

        return to_route('projects.show', $project);
    }
}
