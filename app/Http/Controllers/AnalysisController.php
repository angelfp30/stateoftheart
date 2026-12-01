<?php

namespace App\Http\Controllers;

use App\Actions\CreateAnalysisRun;
use App\Actions\RequestAuthorizedWebAnalysis;
use App\Actions\RequestFileSearchPreparation;
use App\Actions\RequestScientificProcessing;
use App\Exceptions\ProjectFilesBusy;
use App\Models\AnalysisRun;
use App\Models\Project;
use App\Models\RunScientificProcessing;
use App\Services\Analysis\AnalysisConfiguration;
use App\Services\Analysis\AnalysisPresentation;
use App\Services\Analysis\ScientificFailure;
use App\Services\FileSearch\FileSearchCoordinationException;
use App\Services\Operations\WebAnalysisApproval;
use App\Services\Products\ScientificProductData;
use App\Services\Products\ScientificProducts;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Throwable;

final class AnalysisController extends Controller
{
    public function store(Request $request, Project $project, CreateAnalysisRun $create): RedirectResponse
    {
        Gate::authorize('create', [AnalysisRun::class, $project]);
        $input = $request->validate([
            'documents' => ['required', 'array', 'list', 'min:5', 'max:50'],
            'documents.*' => ['required', 'integer', 'min:1', 'distinct'],
            'idempotency_key' => ['required', 'uuid'],
        ]);
        if (! AnalysisPresentation::canStart()) {
            try {
                $run = app(RequestAuthorizedWebAnalysis::class)->handle($request->user(), $project, $input['documents']);
            } catch (Throwable) {
                throw ValidationException::withMessages(['analysis' => 'No hay un permiso vigente para esta selección o el ensayo requiere revisión administrativa. No se ha iniciado transporte desde la web.']);
            }

            return to_route('projects.analyses.show', [$project, $run]);
        }
        $this->assertAvailable();
        // Explicit indexing opt-in is restricted to the existing HTTP-fake testing profile.
        $configuration = AnalysisConfiguration::defaults(2);
        $configuration['indexing_enabled'] = true;
        try {
            $run = $create->handle($request->user(), $project, $input['documents'], $input['idempotency_key'], $configuration);
            if (! RunScientificProcessing::query()->whereKey($run->id)->exists()) {
                app(RequestFileSearchPreparation::class)->handle($request->user(), $run);
                app(RequestScientificProcessing::class)->handle($request->user(), $run, config('gemini.model'));
            }
        } catch (ScientificFailure|FileSearchCoordinationException|ProjectFilesBusy) {
            throw ValidationException::withMessages(['analysis' => 'No se pudo admitir la solicitud. Actualiza el estado antes de reintentar; se conserva la misma clave de solicitud.']);
        }

        return to_route('projects.analyses.show', [$project, $run]);
    }

    public function start(Request $request, Project $project, AnalysisRun $analysis): RedirectResponse
    {
        Gate::authorize('transition', $analysis);
        if (! AnalysisPresentation::canStart()) {
            try {
                app(RequestAuthorizedWebAnalysis::class)->handle($request->user(), $project,
                    array_values(array_map(intval(...), $analysis->runDocuments()->pluck('document_id')->all())), $analysis->id);
            } catch (Throwable) {
                throw ValidationException::withMessages(['analysis' => 'El inicio requiere un permiso vigente para este corpus y un estado operativo válido.']);
            }

            return to_route('projects.analyses.show', [$project, $analysis]);
        }
        $this->assertAvailable();
        try {
            app(RequestScientificProcessing::class)->handle($request->user(), $analysis, config('gemini.model'));
        } catch (ScientificFailure|FileSearchCoordinationException) {
            throw ValidationException::withMessages(['analysis' => 'La ejecución no admite el inicio en su estado actual. Actualiza para consultar el estado persistido.']);
        }

        return to_route('projects.analyses.show', [$project, $analysis]);
    }

    public function show(Request $request, Project $project, AnalysisRun $analysis): Response
    {
        Gate::authorize('view', $analysis);
        $results = null;
        $resultError = null;
        try {
            $results = app(ScientificProductData::class)->build($request->user(), $analysis);
        } catch (ScientificFailure) {
            $resultError = 'No se pueden validar los resultados persistidos. No se ofrecen productos sin verificar.';
        }

        return Inertia::render('analyses/Show', [
            'project' => $project->only(['id', 'title']),
            'analysis' => AnalysisPresentation::summary($analysis),
            'results' => $results,
            'resultError' => $resultError,
            'canStart' => $request->user()->can('transition', $analysis) && ((app(WebAnalysisApproval::class)->available($project)['id'] ?? null) === $analysis->id || (AnalysisPresentation::canStart()
                && $analysis->status->value === 'queued' && $analysis->fileSearch?->preparation_status->value === 'ready'
                && ! RunScientificProcessing::query()->whereKey($analysis->id)->exists())),
        ]);
    }

    public function download(Request $request, Project $project, AnalysisRun $analysis, string $format): HttpResponse
    {
        Gate::authorize('view', $analysis);
        $name = match ($format) {
            'docx' => 'state-of-the-art.docx', 'html' => 'reports.html', 'json' => 'reports.json', default => abort(404)
        };
        try {
            $products = app(ScientificProducts::class);
            $products->generate($request->user(), $analysis);
            $bytes = $products->read($request->user(), $analysis, $name);
        } catch (ScientificFailure) {
            abort(409, 'El producto no está disponible o no supera la verificación de integridad.');
        }

        return response($bytes, 200, [
            'Content-Type' => match ($format) {
                'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'html' => 'text/html; charset=UTF-8', default => 'application/json'
            },
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function assertAvailable(): void
    {
        if (! AnalysisPresentation::canStart()) {
            throw ValidationException::withMessages(['analysis' => 'Inicio deshabilitado. El procesamiento solo está disponible en pruebas autorizadas con HTTP simulado; Gemini real permanece deshabilitado.']);
        }
    }
}
