<?php

namespace Tests\Support;

use App\Actions\CreateAnalysisRun;
use App\Models\AnalysisRun;
use App\Models\Document;
use App\Models\Project;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

final class AnalysisRunFixtures
{
    public static function project(int $count = 5): Project
    {
        $project = Project::factory()->create(['research_topic' => 'Síntesis comparativa de investigación']);
        for ($i = 0; $i < $count; $i++) {
            self::document($project);
        }

        return $project;
    }

    public static function document(Project $project): Document
    {
        $bytes = PdfFixtureFactory::make('text').'% '.Str::uuid()."\n";
        $document = Document::factory()->for($project)->create([
            'private_path' => 'projects/'.$project->id.'/'.Str::uuid().'.pdf',
            'sha256' => hash('sha256', $bytes), 'size' => strlen($bytes),
        ]);
        Storage::disk('documents')->put($document->private_path, $bytes);

        return $document;
    }

    /** @return list<int> */
    public static function ids(Project $project): array
    {
        return $project->documents()->orderBy('id')->pluck('id')->all();
    }

    public static function run(Project $project): AnalysisRun
    {
        return app(CreateAnalysisRun::class)->handle($project->user, $project, self::ids($project), (string) Str::uuid());
    }
}
