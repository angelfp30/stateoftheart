<?php

namespace App\Http\Controllers;

use App\Actions\DeleteProject;
use App\Enums\DocumentStatus;
use App\Enums\ProjectStatus;
use App\Exceptions\DocumentOperationFailed;
use App\Exceptions\ProjectFilesBusy;
use App\Http\Requests\Projects\StoreProjectRequest;
use App\Http\Requests\Projects\UpdateProjectRequest;
use App\Models\Document;
use App\Models\Project;
use App\Models\User;
use App\Services\Analysis\AnalysisPresentation;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class ProjectController extends Controller
{
    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Project::class);
        $request->validate(['page' => ['sometimes', 'integer', 'min:1']]);
        $projects = Project::query()->ownedBy($request->user())
            ->select(['id', 'title', 'status', 'created_at', 'updated_at'])
            ->withCount('documents')->orderByDesc('created_at')->orderByDesc('id')->paginate(15);

        return Inertia::render('projects/Index', [
            'projects' => $projects,
            'canCreate' => $request->user()->can('create', Project::class),
        ]);
    }

    public function create(): Response
    {
        Gate::authorize('create', Project::class);

        return Inertia::render('projects/Create');
    }

    public function store(StoreProjectRequest $request): RedirectResponse
    {
        $project = DB::transaction(function () use ($request): Project {
            $user = User::query()->whereKey($request->user()->getKey())->lockForUpdate()->firstOrFail();
            Gate::forUser($user)->authorize('create', Project::class);

            return $user->projects()->create($request->safe()->only(['title', 'research_topic']));
        });
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Proyecto creado.']);

        return to_route('projects.show', $project);
    }

    public function show(Request $request, Project $project): Response
    {
        Gate::authorize('view', $project);
        $project->loadCount('documents');

        return Inertia::render('projects/Show', [
            'project' => $project->only(['id', 'title', 'research_topic', 'status', 'created_at', 'updated_at', 'documents_count']),
            'analysisAvailable' => AnalysisPresentation::canStart(),
            'analyses' => $project->analysisRuns()->latest('id')->paginate(10, ['id', 'project_id', 'status', 'created_at'], 'analyses_page'),
            'canUpload' => $request->user()->can('create', [Document::class, $project]),
            'documentLimits' => [
                'max_file_bytes' => (int) config('documents.max_file_size_kb') * 1024,
                'max_files' => (int) config('documents.max_files_per_project'),
                'max_project_bytes' => (int) config('documents.max_project_size_kb') * 1024,
            ],
            'documents' => $project->documents()->orderByDesc('id')->get()->map(fn (Document $document): array => [
                ...$document->only(['id', 'original_name', 'size', 'status', 'pdf_structure_status', 'text_diagnostic', 'bibliographic_metadata']),
                'can_edit_bibliography' => $request->user()->can('updateBibliography', $document),
                'retry_available' => $project->status === ProjectStatus::Draft && ($document->status === DocumentStatus::UploadFailed || $document->hasExpiredUploadReservation()),
                'can_download' => $request->user()->can('download', $document),
                'can_delete' => $project->status === ProjectStatus::Draft && ($document->status !== DocumentStatus::Uploading || $document->hasExpiredUploadReservation()),
            ]),
            'canUpdate' => $request->user()->can('update', $project),
            'canDelete' => $request->user()->can('delete', $project),
        ]);
    }

    public function edit(Project $project): Response
    {
        Gate::authorize('update', $project);

        return Inertia::render('projects/Edit', [
            'project' => $project->only(['id', 'title', 'research_topic']),
        ]);
    }

    public function update(UpdateProjectRequest $request, Project $project): RedirectResponse
    {
        DB::transaction(function () use ($request, $project): void {
            $lockedProject = Project::query()->whereKey($project->getKey())->lockForUpdate()->firstOrFail();
            Gate::authorize('update', $lockedProject);
            $lockedProject->fill($request->safe()->only(['title', 'research_topic']))->save();
        });
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Proyecto actualizado.']);

        return to_route('projects.show', $project);
    }

    public function destroy(Request $request, Project $project, DeleteProject $deleteProject): RedirectResponse
    {
        Gate::authorize('delete', $project);
        $request->validate(['confirmed' => ['required', 'accepted']]);
        try {
            $complete = $deleteProject->handle($request->user(), $project);
        } catch (ProjectFilesBusy|DocumentOperationFailed $exception) {
            throw ValidationException::withMessages(['project' => $exception->getMessage()]);
        } catch (AuthorizationException|ModelNotFoundException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw ValidationException::withMessages(['project' => 'No se pudo confirmar la eliminación. Actualiza y reintenta.']);
        }
        Inertia::flash('toast', ['type' => $complete ? 'success' : 'info', 'message' => $complete ? 'Proyecto eliminado.' : 'Eliminación pendiente. Continúa para procesar los documentos restantes.']);

        return $complete ? to_route('projects.index') : to_route('projects.show', $project);
    }
}
