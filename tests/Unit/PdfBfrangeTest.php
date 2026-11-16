<?php

use Smalot\PdfParser\Parser;
use Tests\Support\PdfFixtureFactory;

test('bfrange reads whole compact arrays and preserves exact Unicode destinations', function (string $entries, array $expected) {
    $document = (new Parser)->parseContent(PdfFixtureFactory::cmap($entries));
    $font = array_values($document->getFonts())[0];
    expect($font->loadTranslateTable())->toBe($expected);
})->with([
    'compact ligatures' => ['<01><03>[<0041><00660066><0043>]', [1 => 'A', 2 => 'ff', 3 => 'C']],
    'unicode sequences and surrogate pair' => ['<01><03>[<00E9><D83DDE00><006600660069>]', [1 => 'é', 2 => '😀', 3 => 'ffi']],
    'single destination before end' => ['<01><03><0041>', [1 => 'A', 2 => 'B', 3 => 'C']],
    'sequence prefix' => ['<01><02><00660069>', [1 => 'fi', 2 => 'fj']],
    'surrogate range' => ['<01><02><D83DDE00>', [1 => '😀', 2 => '😁']],
    'adjacent entries' => ['<01><01><0041><02><03>[<0042><0043>]', [1 => 'A', 2 => 'B', 3 => 'C']],
    'comments whitespace and lowercase' => ["% own fixture\n<01>\t<02> [<00 e9>% ignored\n<0066 0069>]\r\n", [1 => 'é', 2 => 'fi']],
    'four byte source' => ['<00010000><00010001><0041>', [65536 => 'A', 65537 => 'B']],
    'ordinary byte carry retained' => ['<01><02><00FF>', [1 => 'ÿ', 2 => 'Ā']],
]);

test('bfrange rejects hostile or malformed ranges before uncontrolled expansion', function (string $entries) {
    expect(fn () => (new Parser)->parseContent(PdfFixtureFactory::cmap($entries)))
        ->toThrow(RuntimeException::class);
})->with([
    'reversed' => '<03><01><0041>',
    'mismatched widths' => '<01><0003><0041>',
    'odd width' => '<1><3><0041>',
    'source wider than four bytes' => '<006600660069><00660066006C><0041>',
    'billions of entries' => '<00000000><FFFFFFFF><0000>',
    'aggregate range budget' => '<00000000><00008000><0000><00008001><00010001><0000>',
    'missing array end' => '<01><03>[<0041><0042><0043>',
    'too few destinations' => '<01><03>[<0041><0042>]',
    'too many destinations' => '<01><02>[<0041><0042><0043>]',
    'nested arrays' => '<01><01>[[<0041>]]',
    'invalid internal source triples' => '<01><01>[<0041> BROKEN <0066006C><006600660069><00660066006C>]',
    'incomplete entry' => '<01><03>',
    'invalid hex' => '<01><01>[<ZZZZ>]',
    'incomplete unicode unit' => '<01><01>[<041>]',
    'isolated high surrogate' => '<01><01>[<D800>]',
    'isolated low surrogate' => '<01><01>[<DC00>]',
    'range entering surrogate gap' => '<01><02><D7FF>',
    'range overflowing final unit' => '<01><02><FFFF>',
    'overlong destination' => '<01><01>[<'.str_repeat('0041', 257).'>]',
    'aggregate text budget' => '<0000><4000><'.str_repeat('0041', 256).'>',
]);

test('compact CMap text is decoded coherently instead of silently remapped', function () {
    $document = (new Parser)->parseContent(PdfFixtureFactory::make('cmap-compact'));
    expect(trim($document->getText()))->toBe('AffC');
});

test('the maximum technical bfrange mapping budget is bounded and supported', function () {
    $document = (new Parser)->parseContent(PdfFixtureFactory::cmap('<00000000><00007FFF><0000><00008000><0000FFFF><0000>'));
    $table = array_values($document->getFonts())[0]->loadTranslateTable();
    expect($table)->toHaveCount(65536)->and($table[65535])->toBe(mb_chr(32767, 'UTF-8'));
});
