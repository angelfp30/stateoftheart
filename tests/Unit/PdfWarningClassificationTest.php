<?php

use Symfony\Component\Process\Process;
use Tests\Support\PdfFixtureFactory;

beforeEach(function () {
    $this->warningDirectory = sys_get_temp_dir().'/f17-warning-'.bin2hex(random_bytes(8));
    mkdir($this->warningDirectory, 0700);
});
afterEach(function () {
    foreach (glob($this->warningDirectory.'/*') ?: [] as $file) {
        unlink($file);
    }
    rmdir($this->warningDirectory);
});
test('real parser warning origin differs but unclassified warnings remain safely inconclusive', function (string $mode) {
    $path = $this->warningDirectory.'/synthetic.pdf';
    file_put_contents($path, PdfFixtureFactory::make($mode === 'structural-warning' ? 'compressed' : 'text'));
    $hash = hash_file('sha256', $path);
    $process = new Process([PHP_BINARY, '-d', 'memory_limit=128M', dirname(__DIR__).'/Support/pdf_warning_worker.php', $path, $mode], dirname(__DIR__, 2), null, null, 15);
    $process->mustRun();
    $output = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    if ($mode === 'text-warning' || $mode === 'text-exception') {
        expect($output['warning_in_get_text'])->toBeTrue()->and($output['warning_in_parse_file'])->toBeFalse();
    }
    if (str_ends_with($mode, 'warning')) {
        expect($output['result']['structure'])->toBe('inconclusive')
            ->and($output['result']['text_diagnostic'])->toBe('error')
            ->and($output['result']['reason'])->toBe('local_parser_warning');
    } elseif ($mode === 'text-exception') {
        expect($output['result']['structure'])->toBe('valid_by_local_parser')
            ->and($output['result']['text_diagnostic'])->toBe('error');
    } else {
        expect($output['result']['structure'])->toBe('valid_by_local_parser')
            ->and($output['result']['text_diagnostic'])->toBe('recovered');
    }
    expect($output['result']['gemini_processing'])->toBe('not_tested')
        ->and(hash_file('sha256', $path))->toBe($hash)
        ->and($process->getErrorOutput())->toBe('')
        ->and($process->getOutput())->not->toContain('Synthetic text conversion warning', 'Synthetic text conversion exception');
})->with(['normal', 'text-warning', 'text-exception', 'structural-warning']);
