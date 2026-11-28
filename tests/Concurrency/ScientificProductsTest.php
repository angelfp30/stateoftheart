<?php

use App\Actions\CreateAnalysisRun;
use App\Actions\RequestScientificProcessing;
use App\Enums\AnalysisRunStatus;
use App\Jobs\AdvanceScientificProcessing;
use App\Models\AnalysisRun;
use App\Models\RunScientificProcessing;
use App\Models\RunStage;
use App\Models\User;
use App\Services\Analysis\ScientificFailure;
use App\Services\Analysis\ScientificProcessing;
use App\Services\Analysis\ScientificResults;
use App\Services\Claims\P6Prompt;
use App\Services\FileSearch\FileSearchAdmission;
use App\Services\FileSearch\FileSearchDocumentClock;
use App\Services\Products\ScientificProductData;
use App\Services\Products\ScientificProductRenderer;
use App\Services\Products\ScientificProducts;
use App\Services\Utilization\P5Prompt;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\FileSearchTrialFakeProvider;
use Tests\Support\P1Fixtures;
use Tests\Support\ScientificFixtures;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(DatabaseMigrations::class);

function productRun(int $documents = 5, ?int $steps = null): AnalysisRun
{
    [$run] = ScientificFixtures::ready($documents);
    app(RequestScientificProcessing::class)->handle($run->project->user, $run, 'gemini-4-hydrogen');
    productAdvance($run, $steps ?? 2 * $documents + 5);

    return $run;
}

function productAdvance(AnalysisRun $run, int $steps): void
{
    for ($i = 0; $i < $steps; $i++) {
        (new AdvanceScientificProcessing($run->id, RunScientificProcessing::query()->findOrFail($run->id)->generation))
            ->handle(app(ScientificProcessing::class));
    }
}

function productXml(string $bytes): DOMXPath
{
    $path = tempnam(storage_path('framework/testing'), 'docx-');
    file_put_contents($path, $bytes);
    try {
        $zip = new ZipArchive;
        expect($zip->open($path))->toBeTrue();
        foreach (['[Content_Types].xml', '_rels/.rels', 'word/document.xml', 'word/styles.xml', 'word/_rels/document.xml.rels'] as $name) {
            expect($zip->locateName($name))->not->toBeFalse();
        }
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (str_ends_with($name, '.xml') || str_ends_with($name, '.rels')) {
                $xml = $zip->getFromIndex($i);
                expect((new DOMDocument)->loadXML($xml, LIBXML_NONET))->toBeTrue();
                expect($xml)->not->toContain('TargetMode="External"', 'vbaProject', 'INCLUDETEXT');
            }
        }
        $document = new DOMDocument;
        $document->loadXML($zip->getFromName('word/document.xml'), LIBXML_NONET);
        $styleDocument = new DOMDocument;
        $styleDocument->loadXML($zip->getFromName('word/styles.xml'), LIBXML_NONET);
        $styles = new DOMXPath($styleDocument);
        $styles->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
        expect($styles->evaluate('string(//w:docDefaults//w:rFonts/@w:ascii)'))->toBe('Times New Roman')
            ->and($styles->evaluate('string(//w:docDefaults//w:sz/@w:val)'))->toBe('24')
            ->and($styles->evaluate('string(//w:style[@w:styleId="SotaBody"]//w:spacing/@w:line)'))->toBe('360')
            ->and($styles->evaluate('string(//w:style[@w:styleId="SotaBody"]//w:spacing/@w:lineRule)'))->toBe('auto')
            ->and($styles->evaluate('string(//w:style[@w:styleId="SotaBody"]//w:spacing/@w:after)'))->toBe('120');

        $zip->close();
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');

        return $xpath;
    } finally {
        unlink($path);
    }
}

test('persisted corpus products preserve exact blocks references reports and regenerate offline', function (int $documents) {
    // These two bundles deliberately remain on the private ignored real disk for manual inspection.
    $run = productRun($documents);
    $owner = $run->project->user;
    $products = app(ScientificProducts::class);
    $stages = RunStage::query()->where('run_id', $run->id)->orderBy('position')->get()->map->getAttributes()->all();
    $manifest = $products->generate($owner, $run);
    $report = json_decode($products->read($owner, $run, 'reports.json'), true, 512, JSON_THROW_ON_ERROR);
    $p4 = app(ScientificResults::class)->get($owner, $run, 'P4');
    $p5 = app(ScientificResults::class)->get($owner, $run, 'P5');
    $p6 = app(ScientificResults::class)->get($owner, $run, 'P6');
    expect($run->fresh()->status)->toBe(AnalysisRunStatus::Completed)
        ->and($report['availability'])->toBe('technically_complete')
        ->and($report['writing']['writing_blocks'])->toBe($p4['writing_blocks'])
        ->and($report['utilization']['usage_matches'])->toBe($p5['usage_matches'])
        ->and($report['utilization']['source_usage'])->toBe($p5['source_usage'])
        ->and($report['traceability']['claims'])->toBe($p6['claims'])
        ->and($report['traceability']['coverage'])->toBe($p6['coverage'])
        ->and($report['scientifically_approved'])->toBeFalse();
    $xpath = productXml($products->read($owner, $run, 'state-of-the-art.docx'));
    $paragraphs = array_map(fn ($node) => $node->textContent, iterator_to_array($xpath->query('//w:body/w:p')));
    $offset = array_search($p4['writing_blocks'][0]['content'], $paragraphs, true);
    expect($offset)->not->toBeFalse();
    foreach ($p4['writing_blocks'] as $index => $block) {
        expect($paragraphs[$offset + $index])->toBe($block['content']);
    }
    foreach ($report['references'] as $reference) {
        expect(implode("\n", $paragraphs))->toContain('['.$reference['label'].'] '.$reference['original_name']);
    }
    $html = $products->read($owner, $run, 'reports.html');
    $htmlDom = new DOMDocument;
    $previous = libxml_use_internal_errors(true);
    try {
        expect($htmlDom->loadHTML($html, LIBXML_NONET))->toBeTrue();
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
    $htmlPath = new DOMXPath($htmlDom);
    expect($htmlPath->query('//section')->length)->toBe(9)
        ->and($htmlPath->query('//table')->length)->toBeGreaterThan(5)
        ->and($htmlPath->query('//script|//link|//iframe|//details[@open]')->length)->toBe(0)
        ->and($htmlPath->query('//pre[not(ancestor::details)]')->length)->toBe(0);
    foreach ($htmlPath->query('//section[@id="writing"]//article[@class="writing"]/p[@class="source-text"]') as $index => $node) {
        expect($node->textContent)->toBe($p4['writing_blocks'][$index]['content']);
    }
    expect($htmlPath->query('//section[@id="references"]')->item(0)->textContent)->not->toContain('"extraction"');
    foreach (['top', 'bottom', 'left', 'right'] as $side) {
        expect($xpath->evaluate('string(//w:pgMar/@w:'.$side.')'))->toBe('1440');
    }
    expect($xpath->document->textContent)->not->toContain('SHA-256', 'technically_complete');

    $p2 = app(ScientificResults::class)->get($owner, $run, 'P2');
    expect($report['findings']['candidate_count'])->toBe($p2['candidate_count'])
        ->and($report['gaps'])->toBe(array_values(array_filter($p2['findings'], fn ($row) => $row['proposal']['type'] === 'research_gap')));
    foreach ($report['extraction'] as $document) {
        $p1 = app(ScientificResults::class)->get($owner, $run, 'P1', $document['run_document_id']);
        expect($document['extraction']['facts'])->toBe($p1['facts'])
            ->and($document['extraction']['supported_count'])->toBe($p1['supported_count'])
            ->and($document['extraction']['evidence'])->toBe($p1['evidence'])
            ->and($document['bibliography_verified'])->toBeFalse();
    }
    expect($products->generate($owner, $run))->toBe($manifest);
    $regenerated = $products->generate($owner, $run, regenerate: true);
    expect($regenerated['generation'])->not->toBe($manifest['generation'])
        ->and($regenerated['source_sha256'])->toBe($manifest['source_sha256'])
        ->and(json_decode($products->read($owner, $run, 'reports.json'), true))->toBe($report)
        ->and(RunStage::query()->where('run_id', $run->id)->orderBy('position')->get()->map->getAttributes()->all())->toBe($stages);
    Http::assertSentCount(2 * $documents + 5);
    if ($documents === 5 && getenv('EVIDENCE_CORPUS_PATH')) {
        $oracle = json_decode(file_get_contents(getenv('EVIDENCE_CORPUS_PATH').'/referencia_corpus.json'), true, 64, JSON_THROW_ON_ERROR);
        foreach ([0 => '8 puntos [D1]', 1 => '7 puntos [D2]', 2 => 'reducción de 3 puntos [D3]'] as $index => $text) {
            $claim = array_values(array_filter($report['traceability']['claims'], fn ($claim) => $claim['source_text'] === $text))[0];
            expect($claim['evidence_links'])->not->toBeEmpty();
            foreach ($claim['evidence_links'] as $link) {
                expect($link['page_nullable'])->toBe($oracle['documents'][$index]['expected_fields']['C06']['page']);
            }
        }
    }
    $label = $documents === 7 ? 'seven-technical' : (getenv('EVIDENCE_CORPUS_PATH') ? 'approved-five' : 'portable-five');
    Storage::disk('scientific_products')->put('samples/'.$label.'.json', json_encode($regenerated, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    foreach ($regenerated['files'] as $name => $file) {
        Storage::disk('scientific_products')->put('samples/'.$label.'/'.$name,
            Storage::disk('scientific_products')->get($file['path']));
    }
})->with([5, 7]);

test('early and P4-only products remain partial with stage-specific availability', function (int $steps, bool $docx) {
    Storage::fake('scientific_products');
    $run = productRun(5, $steps);
    $products = app(ScientificProducts::class);
    $manifest = $products->generate($run->project->user, $run);
    $data = json_decode($products->read($run->project->user, $run, 'reports.json'), true);
    expect($manifest['availability'])->toBe('partial')->and($data['docx_available'])->toBe($docx)
        ->and($data['utilization'])->toBeNull()->and($data['traceability'])->toBeNull()
        ->and(isset($manifest['files']['state-of-the-art.docx']))->toBe($docx);
    if ($docx) {
        $xpath = productXml($products->read($run->project->user, $run, 'state-of-the-art.docx'));
        expect($xpath->document->textContent)->toContain('PRODUCTO PARCIAL');
    } else {
        expect(fn () => $products->read($run->project->user, $run, 'state-of-the-art.docx'))->toThrow(ScientificFailure::class);
    }
    Http::assertSentCount($steps);
})->with([[1, false], [13, true]]);

test('failed annotation reports retain diagnostics proposals and coverage without definitive status', function (string $stage, string $outcome) {
    Storage::fake('scientific_products');
    $run = productRun(5, $stage === 'P5' ? 13 : 14);
    ScientificFixtures::fake($run, function ($request) use ($stage, $outcome) {
        if (($request['system_instruction'] ?? null) === ($stage === 'P5' ? P5Prompt::INSTRUCTION : P6Prompt::INSTRUCTION)) {
            if ($outcome === 'uncertain') {
                throw new ConnectionException('Synthetic unknown outcome.');
            }

            return Http::response(P1Fixtures::envelope(['invalid' => true]));
        }

        return null;
    });
    productAdvance($run, $stage === 'P5' ? 2 : 1);
    $products = app(ScientificProducts::class);
    $products->generate($run->project->user, $run);
    $report = json_decode($products->read($run->project->user, $run, 'reports.json'), true);
    $key = $stage === 'P5' ? 'utilization' : 'traceability';
    expect($report['availability'])->toBe('partial')->and($report[$key]['technical_valid'])->toBeFalse()
        ->and($report[$key]['error'])->not->toBeNull()->and($report['docx_available'])->toBeTrue();
    if ($stage === 'P5') {
        expect($report['traceability']['technical_valid'])->toBeTrue();
    }
})->with([['P5', 'invalid'], ['P6', 'invalid'], ['P5', 'uncertain'], ['P6', 'uncertain']]);

test('products reject other owners altered files altered sources and cross-run manifests', function () {
    Storage::fake('scientific_products');
    $run = productRun();
    $owner = $run->project->user;
    $products = app(ScientificProducts::class);
    $manifest = $products->generate($owner, $run);
    $other = User::factory()->create();
    expect(fn () => $products->generate($other, $run))->toThrow(AuthorizationException::class)
        ->and(fn () => $products->read($other, $run, 'reports.json'))->toThrow(AuthorizationException::class)
        ->and(fn () => $products->read($owner, $run, '../reports.json'))->toThrow(ScientificFailure::class);
    $disk = Storage::disk('scientific_products');
    $disk->put($manifest['files']['state-of-the-art.docx']['path'], 'altered');
    expect(fn () => $products->read($owner, $run, 'state-of-the-art.docx'))->toThrow(ScientificFailure::class)
        ->and(fn () => $products->generate($owner, $run))->toThrow(ScientificFailure::class);
    $products->generate($owner, $run, regenerate: true);
    $row = RunStage::query()->where('run_id', $run->id)->where('stage', 'P4')->firstOrFail();
    DB::table('run_stages')->where('id', $row->id)->update(['result_body' => $row->result_body.' ']);
    expect(fn () => $products->generate($owner, $run, regenerate: true))->toThrow(ScientificFailure::class);
    DB::table('run_stages')->where('id', $row->id)->update(['result_body' => $row->result_body]);
    // A genuine second execution over the same documents must not inherit the first product.
    $second = app(CreateAnalysisRun::class)->handle($owner, $run->project,
        $run->runDocuments()->pluck('document_id')->all(), (string) Str::uuid());
    $secondManifest = $products->generate($owner, $second);
    expect($secondManifest['run_id'])->not->toBe($manifest['run_id'])
        ->and($secondManifest['source_sha256'])->not->toBe($manifest['source_sha256'])
        ->and(fn () => $products->read($owner, $second, 'state-of-the-art.docx'))->toThrow(ScientificFailure::class);
    $disk->put($second->id.'/'.$secondManifest['source_sha256'].'/manifest.enc',
        $disk->get($run->id.'/'.$manifest['source_sha256'].'/manifest.enc'));
    expect(fn () => $products->read($owner, $second, 'reports.json'))->toThrow(ScientificFailure::class);
});

test('private products remain readable and regenerable after actual simulated store cleanup', function () {
    Storage::fake('scientific_products');
    $run = productRun();
    $owner = $run->project->user;
    $products = app(ScientificProducts::class);
    $products->generate($owner, $run);
    $before = $products->read($owner, $run, 'reports.json');
    $preparation = $run->fileSearch;
    config(['file_search.simulate_cleanup' => true, 'file_search.allow_real' => true]);
    $provider = new FileSearchTrialFakeProvider($run->id);
    Http::fake(['https://generativelanguage.googleapis.com/*' => $provider(...)]);
    for ($i = 0; $i < 30 && $preparation->fresh()->cleanup_status->value !== 'completed'; $i++) {
        $clock = app(FileSearchDocumentClock::class);
        $clock->elapsed += 2;
        if (($next = $preparation->fresh()->getAttribute('next_action_at')) !== null) {
            $clock->elapsed += max(0, $clock->now()->diffInSeconds($next, false));
        }
        app(FileSearchAdmission::class)->cleanup($owner, $run->id,
            resume: $preparation->fresh()->cleanup_status->value !== 'not_requested', documentConsent: true);
    }
    expect($preparation->fresh()->cleanup_status->value)->toBe('completed');
    config(['file_search.allow_real' => false]);
    Http::fake(fn () => throw new RuntimeException('Products must stay offline.'));
    expect($products->read($owner, $run, 'reports.json'))->toBe($before);
    $products->generate($owner, $run, regenerate: true);
    expect($products->read($owner, $run, 'reports.json'))->toBe($before);
});

test('DOCX preserves headings citations Unicode XML metacharacters and whitespace without invented bibliography', function () {
    $text = "  Síntesis & <comparación> \"literal\" — α β ñ 日本語 😀\t[D1]\n[D2]  ";
    $data = ['run_id' => 123, 'availability' => 'partial', 'topic' => 'Tema & <seguro>',
        'notice' => ScientificProductData::NOTICE, 'reference_policy' => ScientificProductData::REFERENCES,
        'writing' => ['writing_blocks' => [
            ['block_type' => 'heading', 'content' => 'Eje temático'],
            ['block_type' => 'paragraph', 'content' => $text],
        ]],
        'references' => [['label' => 'D1', 'original_name' => 'Artículo & <uno>.pdf', 'sha256' => str_repeat('a', 64)]]];
    $path = tempnam(storage_path('framework/testing'), 'word-');
    try {
        app(ScientificProductRenderer::class)->docx($data, $path);
        $xpath = productXml(file_get_contents($path));
        $paragraphs = $xpath->query('//w:body/w:p');
        expect($xpath->query('//w:p[w:pPr/w:pStyle[@w:val="SotaBody"]]')->item(0)->textContent)->toBe($text)
            ->and($xpath->document->textContent)->not->toContain('doi.org', 'et al.', 'SHA-256', str_repeat('a', 64))
            ->and($xpath->query('//w:p[w:pPr/w:pStyle[@w:val="SotaHeading"]][.//w:t="Eje temático"]//w:b')->length)->toBeGreaterThan(0);
    } finally {
        unlink($path);
    }
});
