<?php

use App\Services\Documents\BoundedPdfProcess;
use App\Services\Documents\PdfInspector;
use App\Services\Documents\PopplerPdfText;
use App\Services\Evidence\PdfFragmentComparison;
use Tests\Support\PdfFixtureFactory;
use Tests\TestCase;

pest()->extend(TestCase::class);

function syntheticPoppler(?string $failure = null): PopplerPdfText
{
    return new class($failure) extends PopplerPdfText
    {
        public int $calls = 0;

        public function __construct(private readonly ?string $failure) {}

        public function extract(string $path, int $expectedPages, int $maxOutput, float $deadline): array
        {
            $this->calls++;
            if ($this->failure !== null) {
                throw new RuntimeException($this->failure);
            }
            expect($expectedPages)->toBe(1)->and($maxOutput)->toBe(16777216);

            return ['pages' => ["before\xef\xbf\xbdafter"], 'version' => '25.06.0', 'replacements' => 1];
        }
    };
}

test('fallback validates real generated compatibility after structural preflight and preserves original identity', function (string $kind) {
    $bytes = PdfFixtureFactory::compatibility($kind);
    $path = tempnam(sys_get_temp_dir(), 'sota-compatibility-');
    file_put_contents($path, $bytes);
    try {
        $native = syntheticPoppler();
        $result = (new PdfInspector($native))->inspect($path, 10485760, 16777216, 128);
        expect($native->calls)->toBe(1)->and($result)->toMatchArray([
            'structure' => 'valid_by_local_parser', 'text_diagnostic' => 'recovered',
            'replacement_characters' => 1, 'reason' => 'local_text_replacements',
            'sha256' => hash('sha256', $bytes), 'parser_version' => 's2.13.1+p25.06.0',
            'gemini_processing' => 'not_tested',
        ])->not->toHaveKey('_pages')->and(file_get_contents($path))->toBe($bytes);
    } finally {
        unlink($path);
    }
})->with(['ascii85', 'unicode-pair', 'unicode-unpaired', 'actual-text']);

test('fallback never overrides invalid preflight encryption or parser failure', function (string $kind) {
    $path = tempnam(sys_get_temp_dir(), 'sota-closed-');
    file_put_contents($path, PdfFixtureFactory::make($kind));
    try {
        $native = syntheticPoppler();
        $result = (new PdfInspector($native))->inspect($path, 10485760, 16777216, 128);
        expect($native->calls)->toBe(0)->and($result['structure'])->not->toBe('valid_by_local_parser');
    } finally {
        unlink($path);
    }
})->with(['fake', 'empty', 'truncated', 'bad-xref', 'encrypted']);

test('Smalot remains primary and failed native fallback never fabricates text', function () {
    $path = tempnam(sys_get_temp_dir(), 'sota-primary-');
    try {
        $native = syntheticPoppler('poppler_binary_unavailable');
        $inspector = new PdfInspector($native);
        file_put_contents($path, PdfFixtureFactory::make('text'));
        expect($inspector->inspect($path, 10485760, 16777216, 128)['text_diagnostic'])->toBe('recovered')
            ->and($native->calls)->toBe(0);
        file_put_contents($path, PdfFixtureFactory::compatibility('unicode-pair'));
        clearstatcache(true, $path);
        $result = $inspector->inspect($path, 10485760, 16777216, 128, withText: true);
        expect($result['text_diagnostic'])->toBe('error')->and($result['fallback_reason'])->toBe('poppler_binary_unavailable')
            ->and($result['_pages'])->toBe([]);
    } finally {
        unlink($path);
    }
});

test('F2.4 uses the same fallback and keeps replacement uncertainty local without joining segments', function () {
    $bytes = PdfFixtureFactory::compatibility('unicode-pair');
    $comparison = new PdfFragmentComparison(new PdfInspector(syntheticPoppler()));
    $hash = hash('sha256', $bytes);
    expect($comparison->compare($bytes, $hash, 'before', 1))->toBe(['status' => 'page_matches', 'local_pages' => [1]])
        ->and($comparison->compare($bytes, $hash, 'after', null))->toBe(['status' => 'located_page_unavailable', 'local_pages' => [1]])
        ->and($comparison->compare($bytes, $hash, 'before after', 1)['status'])->toBe('fragment_not_located')
        ->and($comparison->compare($bytes, $hash, 'beforeafter', 1)['status'])->toBe('fragment_not_located')
        ->and($comparison->compare($bytes, $hash, "before\xef\xbf\xbdafter", 1)['status'])->toBe('local_unverifiable')
        ->and($comparison->compare($bytes, str_repeat('0', 64), 'before', 1)['status'])->toBe('original_mismatch');
    expect(PdfFragmentComparison::matches(['one', 'two'], 'one two'))->toBe([])
        ->and(PdfFragmentComparison::matches(["a\xef\xbf\xbdb\xef\xbf\xbdc", 'b'], 'b'))->toBe([1, 2]);
});

test('native output has strict Unicode physical page boundaries size and stderr contracts', function (string $fault) {
    $text = "alpha\fbeta\f";
    $stderr = '';
    $pages = 2;
    $limit = 1024;
    match ($fault) {
        'stderr' => $stderr = 'Syntax Warning: repair',
        'invalid utf8' => $text = "alpha\xed\xa0\xb5\fbeta\f",
        'missing terminal boundary' => $text = 'alpha',
        'page count' => $pages = 3,
        'output' => $limit = 2,
        'no pages' => $pages = 0,
    };
    expect(fn () => PopplerPdfText::pages($text, $stderr, $pages, $limit, '25.06.0'))->toThrow(RuntimeException::class);
})->with(['stderr', 'invalid utf8', 'missing terminal boundary', 'page count', 'output', 'no pages']);

test('valid native output retains replacements and physical pages verbatim', function () {
    $text = "left\xef\xbf\xbdright\fsecond\f";
    expect(PopplerPdfText::pages($text, '', 2, 1024, '25.06.0'))->toBe([
        'pages' => ["left\xef\xbf\xbdright", 'second'], 'version' => '25.06.0', 'replacements' => 1,
    ]);
});

test('native identity metadata and process failures are fail closed rather than trusting a tool name', function (string $fault) {
    $runner = new class($fault) extends BoundedPdfProcess
    {
        public function __construct(private readonly string $fault) {}

        public function run(string $executable, array $arguments, float $deadline, int $maxOutput): array
        {
            $tool = basename($executable);
            if (in_array($this->fault, ['timeout', 'missing', 'memory', 'output'], true)) {
                throw new RuntimeException('poppler_process_failed');
            }
            if ($arguments === ['-v']) {
                return ['stdout' => '', 'stderr' => $tool.' version '.($this->fault === 'mismatched version' && $tool === 'pdfinfo' ? '24.02.0' : '25.06.0')."\n".
                    ($this->fault === 'xpdf' ? 'Copyright Glyph & Cog' : 'Copyright The Poppler Developers')];
            }
            if ($tool === 'pdfinfo') {
                $info = 'Pages: '.($this->fault === 'pages' ? '2' : '1')."\nEncrypted: ".($this->fault === 'encrypted' ? 'yes' : 'no')."\nPDF version: 1.7\n";
                $info .= match ($this->fault) {
                    'ambiguous pages' => "Pages: 1\n",
                    'ambiguous encryption' => "Encrypted: yes\n",
                    'ambiguous version' => "PDF version: 2.0\n",
                    default => '',
                };

                return ['stdout' => $info, 'stderr' => $this->fault === 'stderr' ? 'warning' : ''];
            }

            return ['stdout' => "alpha\f", 'stderr' => ''];
        }
    };
    $extract = fn () => (new PopplerPdfText($runner))->extract(__FILE__, 1, 1024, hrtime(true) / 1e9 + 1);
    if ($fault === 'valid') {
        expect($extract())->toBe(['pages' => ['alpha'], 'version' => '25.06.0', 'replacements' => 0]);
    } else {
        expect($extract)->toThrow(RuntimeException::class);
    }
})->with(['xpdf', 'mismatched version', 'pages', 'encrypted', 'stderr', 'timeout', 'missing', 'memory', 'output', 'valid', 'ambiguous pages', 'ambiguous encryption', 'ambiguous version']);

test('an unrelated broken Flate stream is never promoted by successful native responses', function () {
    $bytes = PdfFixtureFactory::make('compressed');
    $bytes = preg_replace_callback('/stream\n(.+?)\nendstream/s', fn ($m) => "stream\n!".substr($m[1], 1)."\nendstream", $bytes);
    $path = tempnam(sys_get_temp_dir(), 'sota-corrupt-flate-');
    file_put_contents($path, $bytes);
    try {
        $native = syntheticPoppler();
        $result = (new PdfInspector($native))->inspect($path, 10485760, 16777216, 128);
        expect($native->calls)->toBe(0)->and($result['structure'])->toBe('inconclusive');
    } finally {
        unlink($path);
    }
});
