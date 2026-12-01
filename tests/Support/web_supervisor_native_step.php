<?php

// Synthetic canonical-step/worker stand-in. No Laravel, DB, credentials or HTTP.
// Only the routing result is synthetic: the supervisor and systemd lifecycle are real.
$root = '/var/www/stateoftheart/shared/storage';
if (isset($argv[1]) && str_starts_with($argv[1], '--fixture-worker=')) {
    $phase = substr($argv[1], strlen('--fixture-worker='));
    if (! in_array($phase, ['document', 'science'], true)) {
        exit(2);
    }
    $child = pcntl_fork();
    if ($child === -1) {
        exit(3);
    }
    file_put_contents($root.'/'.$phase.'.pids', getmypid()."\n", FILE_APPEND | LOCK_EX);
    while (true) {
        usleep(100000);
    }
}
if (($argv[1] ?? '') !== 'file-search:web-step') {
    exit(4);
}
$phase = null;
foreach ($argv as $argument) {
    if (str_starts_with($argument, '--phase=')) {
        $phase = substr($argument, 8);
    }
}
$target = trim(file_get_contents($root.'/target'));
$result = match ([$phase, $target]) {
    ['wait', 'document'] => 'document',
    ['document', 'document'], ['science', 'science'] => 'busy',
    ['document', 'science'] => 'science',
    ['science', 'done'] => 'done',
    default => 'halt',
};
file_put_contents($root.'/steps', $phase.':'.$result."\n", FILE_APPEND | LOCK_EX);
echo $result."\n";
exit($result === 'halt' ? 1 : 0);
