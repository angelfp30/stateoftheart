<?php

namespace App\Http\Controllers;

use App\Models\AnalysisRun;
use App\Models\Document;
use App\Models\Project;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class DashboardController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $owner = $request->user();

        return Inertia::render('Dashboard', [
            'summary' => [
                'projects' => Project::query()->ownedBy($owner)->count(),
                'documents' => Document::query()->whereHas('project', fn ($query) => $query->where('user_id', $owner->id))->count(),
                'analyses' => AnalysisRun::query()->ownedBy($owner)->count(),
            ],
            'recentProjects' => Project::query()->ownedBy($owner)->withCount('documents')->latest('updated_at')->latest('id')->limit(5)->get()->map(fn (Project $project) => $project->only(['id', 'title', 'status', 'documents_count', 'updated_at'])),
            'recentAnalyses' => AnalysisRun::query()->ownedBy($owner)->with('project:id,title')->latest('id')->limit(5)->get()->map(fn (AnalysisRun $run) => [
                ...$run->only(['id', 'project_id', 'status', 'created_at']), 'project_title' => $run->project->title,
            ]),
        ]);
    }
}
