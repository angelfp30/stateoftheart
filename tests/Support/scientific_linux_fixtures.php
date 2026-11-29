<?php

use App\Jobs\AdvanceScientificProcessing;
use App\Models\RunScientificProcessing;
use App\Services\FileSearch\FileSearchDocumentClock;
use App\Services\FileSearch\FileSearchTrialWorker;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Tests\Support\LinuxElapsedClock;

require_once __DIR__.'/integrated_trial_fixtures.php';

/** Preparation alone uses the approved accelerated fixture; native jobs never accelerate time. */
function scientificNativeFixture(): array
{
    [$run, $authorization, $prefix, $manifest, $public, $hash] = integratedInput();
    app(FileSearchTrialWorker::class)->within($authorization, 'synthetic-operator', function () use ($run): void {
        integratedPrepare($run);
        integratedDue($run);
    });
    $base = app(FileSearchDocumentClock::class)->now();
    $origin = hrtime(true) / 1e9;
    app()->instance(FileSearchDocumentClock::class, new LinuxElapsedClock($base, $origin));
    Bus::swap(Bus::getFacadeRoot()->dispatcher);
    $processing = RunScientificProcessing::findOrFail($run->id);
    $job = (new AdvanceScientificProcessing($run->id, $processing->generation))->delay(null);
    app('queue')->connection('scientific_trial')->push($job, '', 'scientific-trial-'.$run->id);
    $descriptor = $prefix.'.science-worker.json';
    file_put_contents($descriptor, json_encode(['run_id' => $run->id, 'science' => true,
        'prefix' => $prefix, 'public' => $public, 'hash' => $hash, 'policy' => $manifest['policy'],
        'clock' => $base->format('Y-m-d\TH:i:s.uP'), 'clock_monotonic' => $origin,
        'documents_root' => Storage::disk('documents')->path(''),
        'local_root' => Storage::disk('local')->path('')], JSON_THROW_ON_ERROR));

    return [$run, $authorization, $prefix, $descriptor];
}
