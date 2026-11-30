<?php

use App\Actions\RequestScientificProcessing;
use App\Jobs\AdvanceScientificProcessing;
use App\Models\RunScientificProcessing;
use App\Models\User;
use App\Services\Analysis\ScientificProcessing;
use App\Services\Analysis\ScientificProfile;
use App\Services\FileSearch\FileSearchTrialAuthorization;
use App\Services\Operations\SupervisedTrialPacket as Packet;
use App\Services\Products\ScientificProducts;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\ScientificFixtures;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(DatabaseMigrations::class);

test('export preserves partial and complete provenance private materials and originals using existing readers', function () {
    Storage::fake('local', ['throw' => true]);
    Storage::fake('scientific_products', ['throw' => true]);
    $previousCorpus = getenv('EVIDENCE_CORPUS_PATH');
    putenv('EVIDENCE_CORPUS_PATH');
    try {
        [$run] = ScientificFixtures::ready(7);
    } finally {
        putenv($previousCorpus === false ? 'EVIDENCE_CORPUS_PATH' : 'EVIDENCE_CORPUS_PATH='.$previousCorpus);
    }
    config(['queue.connections.database.retry_after' => 210]);
    ScientificFixtures::fake($run, providerContract: true);
    $profile = ScientificProfile::providerSnapshot(7);
    app(RequestScientificProcessing::class)->handle($run->project->user, $run, $profile['model'], $profile);
    $directory = storage_path('app/private/export-test-'.Str::uuid());
    mkdir($directory, 0700, true);
    $rows = $run->runDocuments()->orderBy('position')->get();
    $ingestion = ['format' => 'corpus-ingestion-v1', 'corpus_id' => 'synthetic-seven', 'state' => 'complete',
        'owner_id' => $run->project->user_id, 'project_id' => $run->project_id, 'manifest_sha256' => str_repeat('a', 64),
        'documents' => $rows->map(fn ($d) => ['position' => $d->position, 'document_id' => $d->document_id,
            'bytes' => $d->size_snapshot, 'sha256' => $d->sha256_snapshot, 'bibliographic_metadata' => $d->bibliographic_metadata_snapshot])->all()];
    Packet::exclusive($directory.'/ingestion.json', Packet::json($ingestion));
    $arguments = ['run' => $run->id, '--owner' => $run->project->user_id,
        '--ingestion' => $directory.'/ingestion.json', '--release-sha' => str_repeat('b', 40), '--out' => $directory.'/bundle'];
    $advance = function (int $steps) use ($run): void {
        for ($i = 0; $i < $steps; $i++) {
            $processing = RunScientificProcessing::findOrFail($run->id);
            (new AdvanceScientificProcessing($run->id, $processing->generation))->handle(app(ScientificProcessing::class));
        }
    };
    try {
        $advance(2); // Export boundary fixture only, not reaccreditation of the scientific journey.
        app(ScientificProducts::class)->generate($run->project->user, $run);
        expect(Artisan::call('scientific:export-corpus', [...$arguments, '--fixture' => true]))->toBe(1);
        expect(is_dir($directory.'/bundle'))->toBeFalse();
        expect(Artisan::call('scientific:export-corpus', [...$arguments, '--fixture' => true, '--allow-partial' => true]))->toBe(0);
        $partial = Packet::read($directory.'/bundle/index.json');
        expect($partial['corpus']['availability'])->toBe('partial')->and($partial['corpus']['simulation_only'])->toBeTrue();
        expect(is_file($directory.'/bundle/evaluators/state-of-the-art.docx'))->toBeFalse();
        $advance(17);
        app(ScientificProducts::class)->generate($run->project->user, $run);
        $arguments['--out'] = $directory.'/complete';
        expect(Artisan::call('scientific:export-corpus', $arguments))->toBe(1); // No fake result passes the default live gate.
        expect(Artisan::call('scientific:export-corpus', [...$arguments, '--fixture' => true]))->toBe(0);
        $index = Packet::read($directory.'/complete/index.json');
        expect($index['corpus']['availability'])->toBe('technically_complete')
            ->and($index['corpus']['simulation_only'])->toBeTrue()
            ->and($index['corpus']['scientifically_approved'])->toBeFalse()
            ->and($index['corpus']['closure_verified'])->toBeFalse();
        expect(glob($directory.'/complete/evaluators/originals/*.pdf'))->toHaveCount(7);
        expect(glob($directory.'/complete/evaluators/articles/*.json'))->toHaveCount(7);
        expect(glob($directory.'/complete/custody/receipts/*.enc'))->toHaveCount(19);
        expect(file_get_contents($directory.'/complete/evaluators/state-of-the-art.docx'))->toStartWith('PK');
        expect(json_decode(file_get_contents($directory.'/complete/evaluators/reports.json'), true, 512, JSON_THROW_ON_ERROR))->toHaveKeys(['extraction', 'gaps', 'traceability', 'findings']);
        foreach ($index['files'] as $name => $file) {
            expect(hash_file('sha256', $directory.'/complete/'.$name))->toBe($file['sha256']);
        }
        $before = Http::recorded()->count();
        expect(Artisan::call('scientific:export-corpus', [...$arguments, '--fixture' => true]))->toBe(1); // No overwrite.
        expect(Artisan::call('scientific:export-corpus', [...$arguments, '--out' => $directory.'/foreign', '--owner' => User::factory()->create()->id, '--fixture' => true]))->toBe(1);
        Storage::disk('documents')->put($rows[0]->document->private_path, 'synthetic corrupt original');
        expect(Artisan::call('scientific:export-corpus', [...$arguments, '--out' => $directory.'/corrupt', '--fixture' => true]))->toBe(1);
        expect(is_dir($directory.'/corrupt'))->toBeFalse();
        expect(Http::recorded()->count())->toBe($before);
        expect(FileSearchTrialAuthorization::LINUX_OPERATIONALLY_APPROVED)->toBeTrue()->and(config('file_search.allow_real'))->toBeFalse();
    } finally {
        app('files')->deleteDirectory($directory);
    }
});
