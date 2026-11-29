<?php

// Deliberately no application, SQL, provider or authorization in descendants.
if (($argv[1] ?? '') === 'escape') {
    posix_setsid();
}
$child = pcntl_fork();
if ($child < 0) {
    exit(1);
}
while (true) {
    sleep(180);
}
