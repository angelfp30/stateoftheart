<?php

use App\Exceptions\ProjectFilesBusy;
use App\Services\Documents\ProjectFileLock;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$directory = $argv[1];
$project = (int) $argv[2];
$exclusive = $argv[3] === 'exclusive';
try {
    $lease = (new ProjectFileLock($directory))->acquire($project, $exclusive);
    echo 'acquired';
    $lease->release();
} catch (ProjectFilesBusy) {
    echo 'blocked';
}
