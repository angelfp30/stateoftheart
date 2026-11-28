<?php

use App\Actions\CreateAnalysisRun;
use App\Actions\RequestScientificProcessing;
use App\Jobs\AdvanceScientificProcessing;
use App\Models\RunScientificProcessing;
use App\Models\RunStage;
use App\Models\User;
use App\Services\Analysis\ScientificProcessing;
use App\Services\Products\ScientificProducts;
use App\Support\BibliographicMetadata;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\ScientificFixtures;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(DatabaseMigrations::class);

test('manual metadata freeze outside scientific identity and enrich offline products without rewriting stages', function () {
    [$run] = ScientificFixtures::ready(5, function ($project): void {
        foreach ($project->documents()->orderBy('id')->get() as $i => $document) {
            if ($i < 2) {
                $document->bibliographic_metadata = [
                    'title' => 'EJEMPLO FICTICIO '.($i + 1).' <sin verificación>',
                    'authors' => ['Ana Ejemplo Ficticio', 'Institución Ficticia'],
                    'year' => 2026, 'journal' => $i === 0 ? 'Revista ficticia; no es una publicación real' : null, 'doi' => null,
                ];
                $document->save();
            }
        }
    });
    $owner = $run->project->user;
    $selected = $run->runDocuments()->orderBy('id')->get();
    $frozen = BibliographicMetadata::validate($selected[0]->bibliographic_metadata_snapshot);
    expect($frozen['title'])->toContain('EJEMPLO FICTICIO');
    expect(fn () => $selected[0]->forceFill(['bibliographic_metadata_snapshot' => null])->save())->toThrow(LogicException::class);
    $document = $selected[0]->document;
    $document->bibliographic_metadata = ['title' => 'Edición posterior'];
    $document->save();
    $same = app(CreateAnalysisRun::class)->handle($owner, $run->project, $selected->pluck('document_id')->all(),
        $run->idempotency_key, $run->configuration_snapshot);
    expect($same->id)->toBe($run->id)->and($same->input_fingerprint)->toBe($run->input_fingerprint);
    $next = app(CreateAnalysisRun::class)->handle($owner, $run->project, $selected->pluck('document_id')->all(),
        (string) Str::uuid(), $run->configuration_snapshot);
    expect($next->input_fingerprint)->toBe($run->input_fingerprint)
        ->and($next->runDocuments()->orderBy('id')->first()->bibliographic_metadata_snapshot['title'])->toBe('Edición posterior')
        ->and($selected[0]->fresh()->bibliographic_metadata_snapshot)->toEqual($frozen);
    app(RequestScientificProcessing::class)->handle($owner, $run, 'gemini-4-hydrogen');
    for ($i = 0; $i < 15; $i++) {
        (new AdvanceScientificProcessing($run->id, RunScientificProcessing::findOrFail($run->id)->generation))
            ->handle(app(ScientificProcessing::class));
    }
    Http::fake(fn () => throw new RuntimeException('Products must never send HTTP.'));
    $stages = RunStage::where('run_id', $run->id)->orderBy('id')->get()->map->getAttributes()->all();
    $products = app(ScientificProducts::class);
    $manifest = $products->generate($owner, $run);
    $json = $products->read($owner, $run, 'reports.json');
    $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    expect($data['format_version'])->toBe(2)
        ->and($data['references'][0]['bibliographic_metadata'])->toBe($frozen)
        ->and($data['references'][0]['bibliography_verified'])->toBeFalse()
        ->and($data['references'][0]['bibliographic_source'])->toBe('user')
        ->and($json)->not->toContain('Edición posterior');
    foreach ($data['references'] as $reference) {
        expect(in_array($reference['document_ref'], array_merge(...array_column($data['writing']['writing_blocks'], 'related_document_refs')), true))->toBeTrue();
    }
    $html = $products->read($owner, $run, 'reports.html');
    expect($html)->toContain('EJEMPLO FICTICIO', '&lt;sin verificación&gt;', 'sin verificación automática')
        ->not->toContain('<sin verificación>');
    $file = tempnam(storage_path('framework/testing'), 'bib-');
    try {
        file_put_contents($file, $products->read($owner, $run, 'state-of-the-art.docx'));
        $zip = new ZipArchive;
        expect($zip->open($file))->toBeTrue();
        $xml = new DOMDocument;
        expect($xml->loadXML($zip->getFromName('word/document.xml'), LIBXML_NONET))->toBeTrue();
        $xpath = new DOMXPath($xml);
        $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
        $paragraphs = array_map(fn ($node) => $node->textContent, iterator_to_array($xpath->query('//w:body/w:p')));
        foreach ($data['writing']['writing_blocks'] as $block) {
            expect($paragraphs)->toContain($block['content']);
        }
        expect($xml->textContent)->toContain($data['references'][0]['catalogue_text']);
        $zip->close();
    } finally {
        unlink($file);
    }
    expect(fn () => $products->read(User::factory()->create(), $run, 'reports.json'))->toThrow(AuthorizationException::class);
    $regenerated = $products->generate($owner, $run, regenerate: true);
    expect($regenerated['source_sha256'])->toBe($manifest['source_sha256'])
        ->and($regenerated['generation'])->not->toBe($manifest['generation'])
        ->and($products->read($owner, $run, 'reports.json'))->toBe($json)
        ->and(RunStage::where('run_id', $run->id)->orderBy('id')->get()->map->getAttributes()->all())->toBe($stages);
    Http::assertNothingSent();
    foreach ($regenerated['files'] as $name => $file) {
        Storage::disk('scientific_products')->put('samples/bibliography-fictional/'.$name,
            Storage::disk('scientific_products')->get($file['path']));
    }
    DB::table('run_documents')->where('id', $selected[0]->id)->update([
        'bibliographic_metadata_snapshot' => json_encode(['authors' => 'invalid'], JSON_THROW_ON_ERROR),
    ]);
    expect(fn () => $products->read($owner, $run, 'reports.json'))->toThrow(ValidationException::class);
    expect(fn () => $products->generate($owner, $run, regenerate: true))->toThrow(ValidationException::class);
    Http::assertNothingSent();
});
