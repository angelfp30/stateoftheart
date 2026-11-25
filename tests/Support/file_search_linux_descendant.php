<?php

// Deliberately no application, SQL, provider or authorization in descendants.
$child = pcntl_fork();
if ($child < 0) {
    exit(1);
}
while (true) {
    sleep(180);
}
