<?php

use Tests\Support\PdfFixtureFactory;

require dirname(__DIR__).'/vendor/autoload.php';

$directory = dirname(__DIR__).'/storage/app/private/f1-1-samples';
if (! is_dir($directory) && ! mkdir($directory, 0700, true)) {
    throw new RuntimeException('Cannot create the private sample directory.');
}

foreach (['text', 'compressed', 'multipage', 'accented', 'scan', 'blank', 'xref-stream', 'incremental', 'encrypted', 'fake', 'empty', 'truncated', 'bad-xref', 'expansion'] as $kind) {
    $path = $directory.'/'.$kind.'.pdf';
    if (is_file($path)) {
        throw new RuntimeException('Sample already exists; it will not be overwritten: '.$kind);
    }
    file_put_contents($path, PdfFixtureFactory::make($kind), LOCK_EX);
    echo $kind.'.pdf'.PHP_EOL;
}
foreach ([10485760, 10485761] as $bytes) {
    $path = $directory.'/size-'.$bytes.'.pdf';
    if (is_file($path)) {
        throw new RuntimeException('Size sample already exists; it will not be overwritten.');
    }
    file_put_contents($path, PdfFixtureFactory::padded($bytes), LOCK_EX);
    echo basename($path).PHP_EOL;
}
