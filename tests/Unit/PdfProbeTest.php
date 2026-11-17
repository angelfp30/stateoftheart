<?php

use Smalot\PdfParser\Config;
use Smalot\PdfParser\Parser;
use Symfony\Component\Process\Process;
use Tests\Support\PdfFixtureFactory;

/** @param list<string> $paths
 * @param  array<string, string>  $environment
 * @return array{exit: int|null, rows: list<array<string, mixed>>, stderr: string}
 */
function runPdfTechnicalProbe(array $paths, array $environment = []): array
{
    $process = new Process(
        [PHP_BINARY, dirname(__DIR__, 2).'/tools/pdf_probe.php', ...$paths],
        dirname(__DIR__, 2),
        $environment,
        null,
        120,
    );
    $process->run();
    $rows = [];
    foreach (explode("\n", trim($process->getOutput())) as $line) {
        if ($line !== '') {
            $rows[] = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        }
    }

    return ['exit' => $process->getExitCode(), 'rows' => $rows, 'stderr' => $process->getErrorOutput()];
}

beforeEach(function () {
    $this->pdfDirectory = sys_get_temp_dir().'/f1-pdf-'.bin2hex(random_bytes(8));
    mkdir($this->pdfDirectory, 0700);
});

afterEach(function () {
    foreach (glob($this->pdfDirectory.'/*') ?: [] as $path) {
        unlink($path);
    }
    rmdir($this->pdfDirectory);
});

test('PDF structure and local text diagnostics are independent', function () {
    $kinds = ['text', 'compressed', 'multipage', 'accented', 'scan', 'blank', 'xref-stream', 'incremental'];
    $paths = [];
    foreach ($kinds as $kind) {
        $path = $this->pdfDirectory.'/'.$kind.'.pdf';
        file_put_contents($path, PdfFixtureFactory::make($kind));
        $paths[] = $path;
    }

    $probe = runPdfTechnicalProbe($paths);
    expect($probe['exit'])->toBe(0)->and($probe['stderr'])->toBe('');
    foreach ($probe['rows'] as $index => $row) {
        expect($row['structure'])->toBe('valid_by_local_parser')
            ->and($row['gemini_processing'])->toBe('not_tested')
            ->and($row['sha256'])->toBe(hash_file('sha256', $paths[$index]));
        if (in_array($kinds[$index], ['scan', 'blank'], true)) {
            expect($row['text_diagnostic'])->toBe('not_recovered')
                ->and($row['text_characters'])->toBe(0);
        } else {
            expect($row['text_diagnostic'])->toBe('recovered')
                ->and($row['text_characters'])->toBeGreaterThan(0);
        }
        expect($row)->not->toHaveKey('text')->not->toHaveKey('private_path');
    }
    expect($probe['rows'][2]['pages'])->toBe(2);
});

test('known damaged and disguised files are rejected with distinct structural reasons', function () {
    $reasons = ['fake' => 'pdf_header_missing', 'empty' => 'empty_file', 'truncated' => 'pdf_eof_missing', 'bad-xref' => 'xref_offset_invalid'];
    $paths = [];
    foreach ($reasons as $kind => $reason) {
        $path = $this->pdfDirectory.'/'.$kind.'.pdf';
        file_put_contents($path, PdfFixtureFactory::make($kind));
        $paths[] = $path;
    }

    $probe = runPdfTechnicalProbe($paths);
    expect($probe['exit'])->toBe(1);
    foreach ($probe['rows'] as $index => $row) {
        expect($row['structure'])->toBe('invalid')
            ->and($row['reason'])->toBe(array_values($reasons)[$index])
            ->and($row['text_diagnostic'])->toBe('not_checked');
    }
});

test('unsupported encryption is not mislabeled as structural corruption', function () {
    $path = $this->pdfDirectory.'/encrypted.pdf';
    file_put_contents($path, PdfFixtureFactory::make('encrypted'));
    $probe = runPdfTechnicalProbe([$path]);

    expect($probe['exit'])->toBe(2)
        ->and($probe['rows'][0]['structure'])->toBe('inconclusive')
        ->and($probe['rows'][0]['reason'])->toBe('encryption_not_supported')
        ->and($probe['rows'][0]['gemini_processing'])->toBe('not_tested');
});

test('the configurable size limit accepts the boundary and distinguishes oversized from invalid', function () {
    $first = $this->pdfDirectory.'/boundary.pdf';
    $second = $this->pdfDirectory.'/over.pdf';
    file_put_contents($first, PdfFixtureFactory::padded(2048));
    file_put_contents($second, PdfFixtureFactory::padded(2049));
    $probe = runPdfTechnicalProbe([$first, $second], ['PDF_MAX_FILE_SIZE_KB' => '2']);

    expect(filesize($first))->toBe(2048)
        ->and(filesize($second))->toBe(2049)
        ->and($probe['exit'])->toBe(1)
        ->and($probe['rows'][0]['structure'])->toBe('valid_by_local_parser')
        ->and($probe['rows'][1]['structure'])->toBe('not_checked')
        ->and($probe['rows'][1]['reason'])->toBe('file_size_limit');
});

test('a decompression restriction remains a diagnostic limitation instead of a corruption verdict', function () {
    $path = $this->pdfDirectory.'/compressed.pdf';
    file_put_contents($path, PdfFixtureFactory::make('compressed'));
    $probe = runPdfTechnicalProbe([$path], ['PDF_PROBE_MAX_DECODED_STREAM_BYTES' => '16']);

    expect($probe['exit'])->toBe(2)
        ->and($probe['rows'][0]['structure'])->toBe('inconclusive')
        ->and($probe['rows'][0]['reason'])->toBe('local_parser_warning')
        ->and($probe['rows'][0]['text_diagnostic'])->toBe('error')
        ->and($probe['rows'][0]['parser_warnings'])->toBeTrue();
});

test('a timed out local inspection is recoverable and does not modify the input', function () {
    $path = $this->pdfDirectory.'/text.pdf';
    file_put_contents($path, PdfFixtureFactory::make('text'));
    $before = hash_file('sha256', $path);
    $probe = runPdfTechnicalProbe([$path], ['PDF_PROBE_TIMEOUT_SECONDS' => '0.001']);

    expect($probe['exit'])->toBe(2)
        ->and($probe['rows'][0]['reason'])->toBe('local_timeout')
        ->and(hash_file('sha256', $path))->toBe($before);

    $retry = runPdfTechnicalProbe([$path]);
    expect($retry['exit'])->toBe(0)
        ->and($retry['rows'][0]['structure'])->toBe('valid_by_local_parser');
});

test('missing files and invalid configuration return technical failures without database access', function () {
    $probe = runPdfTechnicalProbe([$this->pdfDirectory.'/missing.pdf']);
    expect($probe['exit'])->toBe(2)
        ->and($probe['rows'][0]['reason'])->toBe('unreadable_file');

    $invalid = runPdfTechnicalProbe([$this->pdfDirectory.'/missing.pdf'], ['PDF_MAX_FILE_SIZE_KB' => '0']);
    expect($invalid['exit'])->toBe(2)
        ->and($invalid['rows'])->toBe([])
        ->and($invalid['stderr'])->toContain('positive limits');
});

test('compact and spaced CMap arrays are accepted with unchanged input under existing limits', function () {
    foreach (['cmap-compact', 'cmap-spaced'] as $kind) {
        $path = $this->pdfDirectory.'/'.$kind.'.pdf';
        file_put_contents($path, PdfFixtureFactory::make($kind));
        $before = hash_file('sha256', $path);
        $probe = runPdfTechnicalProbe([$path]);
        expect($probe['exit'])->toBe(0)
            ->and($probe['stderr'])->toBe('')
            ->and($probe['rows'][0]['structure'])->toBe('valid_by_local_parser')
            ->and($probe['rows'][0]['text_diagnostic'])->toBe('recovered')
            ->and($probe['rows'][0]['text_characters'])->toBe(4)
            ->and($probe['rows'][0]['gemini_processing'])->toBe('not_tested')
            ->and($probe['rows'][0]['peak_memory_bytes'])->toBeLessThan(128 * 1024 * 1024)
            ->and(hash_file('sha256', $path))->toBe($before);
    }
});

test('adversarial CMaps remain unpublished and inconclusive without exhausting worker memory', function (string $entries) {
    $path = $this->pdfDirectory.'/adversarial.pdf';
    file_put_contents($path, PdfFixtureFactory::cmap($entries));
    $probe = runPdfTechnicalProbe([$path]);
    expect($probe['exit'])->toBe(2)
        ->and($probe['stderr'])->toBe('')
        ->and($probe['rows'][0]['structure'])->toBe('inconclusive')
        ->and($probe['rows'][0]['reason'])->toBe('local_parser_failed')
        ->and($probe['rows'][0]['peak_memory_bytes'])->toBeLessThan(128 * 1024 * 1024)
        ->and($probe['rows'][0]['duration_ms'])->toBeLessThan(15000);
})->with([
    ['<00000000><FFFFFFFF><0000>'],
    ['<01><03>[<0041><006600660069>]'],
    ['<01><01>[<D800>]'],
]);

test('unmapped glyph bytes preserve accepted structure while reporting local text encoding failure', function () {
    // The second glyph has no ToUnicode entry. The parser falls back to raw 0x82.
    $bytes = PdfFixtureFactory::cmap("<01> <01> <0041>\n", '0182');
    $path = $this->pdfDirectory.'/unmapped-glyph.pdf';
    file_put_contents($path, $bytes);
    $config = new Config;
    $config->setRetainImageContent(false);
    $config->setDecodeMemoryLimit(16777216);
    $config->setMaxNestingDepth(128);
    $parsed = (new Parser([], $config))->parseFile($path);
    expect($parsed->getPages())->toHaveCount(1);
    $text = $parsed->getPages()[0]->getText();
    expect(mb_check_encoding($text, 'UTF-8'))->toBeFalse()
        ->and(preg_replace('/[\s\p{Z}\x{FEFF}]+/u', '', $text))->toBeNull()
        ->and(preg_last_error())->toBe(PREG_BAD_UTF8_ERROR);

    $probe = runPdfTechnicalProbe([$path]);
    $result = $probe['rows'][0];
    expect($probe['exit'])->toBe(0)->and($probe['stderr'])->toBe('')
        ->and($result['structure'])->toBe('valid_by_local_parser')
        ->and($result['pages'])->toBe(1)
        ->and($result['text_diagnostic'])->toBe('error')
        ->and($result['reason'])->toBe('local_text_extraction_failed')
        ->and($result['text_characters'])->toBeNull()
        ->and($result['parser_warnings'])->toBeFalse()
        ->and($result['gemini_processing'])->toBe('not_tested')
        ->and($result['sha256'])->toBe(hash('sha256', $bytes))
        ->and(file_get_contents($path))->toBe($bytes);
});
