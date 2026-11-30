<?php

// Isolated OS/PG preflight only. No Laravel, dotenv, schema, jobs, permits or HTTP.
// The Laravel job/reservation lifecycle remains accredited separately by operational CI.
try {
    if (PHP_OS_FAMILY !== 'Linux' || getenv('APP_ENV') !== 'testing' || posix_geteuid() === 0
        || getenv('PGDATABASE') !== 'stateoftheart_testing') {
        throw new RuntimeException('isolated_unprivileged_linux_testing_required');
    }
    $mode = $argv[1] ?? '';
    $root = realpath($argv[2] ?? '');
    $token = $root === false ? '' : basename($root);
    if (! preg_match('/\A[a-f0-9]{24}\z/', $token)
        || $root !== '/var/lib/stateoftheart-preflight/'.$token
        || ! in_array($mode, ['hold', 'wait', 'waiting', 'dead'], true)) {
        throw new RuntimeException('isolated_path_or_mode');
    }
    $seconds = (int) ($argv[3] ?? 0);
    if (! in_array($seconds, [90, 150], true)) {
        throw new RuntimeException('approved_timing_required');
    }
    $emit = static function (string $name, array $data) use ($root): void {
        $f = fopen($root.'/'.$name.'.json', 'x+b');
        if ($f === false) {
            throw new RuntimeException('evidence_exists_or_unavailable');
        }
        try {
            $bytes = json_encode($data, JSON_THROW_ON_ERROR);
            if (fwrite($f, $bytes) !== strlen($bytes) || ! fflush($f) || ! fsync($f)) {
                throw new RuntimeException('evidence_write');
            }
        } finally {
            fclose($f);
        }
    };
    if ($mode === 'wait') {
        // Fork before PDO: descendants never inherit a PostgreSQL socket.
        $child = pcntl_fork();
        if ($child < 0) {
            throw new RuntimeException('fork');
        }
        if ($child === 0) {
            $grandchild = pcntl_fork();
            if ($grandchild < 0) {
                exit(1);
            }
            if ($grandchild === 0) {
                posix_setsid();
            }
            $emit('descendant-'.getmypid(), ['pid' => getmypid()]);
            while (true) {
                sleep(1);
            }
        }
    }
    // DSN fields are supplied in a root-owned synthetic EnvironmentFile, never shared/.env.
    $host = getenv('PGHOST');
    $port = getenv('PGPORT') ?: '5432';
    if (! is_string($host) || ! preg_match('/\A[0-9a-zA-Z.\/-]+\z/', $host) || ! ctype_digit($port)) {
        throw new RuntimeException('testing_connection');
    }
    $pdo = new PDO('pgsql:host='.$host.';port='.$port.';dbname=stateoftheart_testing;connect_timeout=3',
        getenv('PGUSER'), getenv('PGPASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    if ($pdo->query('select current_database()')->fetchColumn() !== 'stateoftheart_testing') {
        throw new RuntimeException('testing_database_identity');
    }
    $application = 'sota-preflight:'.$token.':'.$mode;
    $statement = $pdo->prepare("select set_config('application_name', ?, false), set_config('client_connection_check_interval','250ms',false)");
    $statement->execute([$application]);
    $lock = (int) hexdec(substr($token, 0, 7));
    if ($mode === 'hold') {
        $pdo->query('select pg_advisory_lock('.$lock.')');
        $emit('holder', ['pid' => getmypid(), 'backend' => (int) $pdo->query('select pg_backend_pid()')->fetchColumn()]);
        while (true) {
            sleep(1);
        }
    }
    if ($mode === 'wait') {
        $emit('worker', ['pid' => getmypid(), 'backend' => (int) $pdo->query('select pg_backend_pid()')->fetchColumn(),
            'application' => $application, 'monotonic' => hrtime(true) / 1e9, 'seconds' => $seconds]);
        $socket = getenv('NOTIFY_SOCKET');
        if (! is_string($socket) || $socket === '') {
            throw new RuntimeException('notify_socket');
        }
        $address = str_starts_with($socket, '@') ? "\0".substr($socket, 1) : $socket;
        $stream = stream_socket_client('udg://'.$address, $errno, $reason, 1);
        if ($stream === false) {
            throw new RuntimeException('notify_unavailable');
        }
        stream_set_blocking($stream, false);
        $message = "READY=1\nWATCHDOG_USEC=".($seconds * 1000000)."\nWATCHDOG=1";
        if (fwrite($stream, $message) !== strlen($message)) {
            throw new RuntimeException('notify_incomplete');
        }
        fclose($stream);
        // Intentionally blocked while the observer continues holding its lock.
        $pdo->query('select pg_advisory_lock('.$lock.')');
        throw new RuntimeException('observer_lock_released_early');
    }
    $worker = json_decode(file_get_contents($root.'/worker.json'), true, 16, JSON_THROW_ON_ERROR);
    $statement = $pdo->prepare('select state, wait_event_type from pg_stat_activity where pid=? and application_name=?');
    $statement->execute([$worker['backend'], $worker['application']]);
    $backend = $statement->fetch(PDO::FETCH_ASSOC);
    $held = ! $pdo->query('select pg_try_advisory_lock('.$lock.')')->fetchColumn();
    if (! $held) {
        throw new RuntimeException('observer_lock_not_held');
    }
    if ($mode === 'waiting') {
        if ($backend === false || $backend['wait_event_type'] !== 'Lock' || count(glob($root.'/descendant-*.json')) !== 2) {
            throw new RuntimeException('worker_not_yet_waiting');
        }
    } else {
        $elapsed = hrtime(true) / 1e9 - $worker['monotonic'];
        if ($backend !== false || $elapsed < $seconds || $elapsed > $seconds + 5 || is_dir('/proc/'.$worker['pid'])) {
            throw new RuntimeException('termination_or_backend_deadline');
        }
        foreach (glob($root.'/descendant-*.json') as $path) {
            $child = json_decode(file_get_contents($path), true, 16, JSON_THROW_ON_ERROR);
            if (is_dir('/proc/'.$child['pid'])) {
                throw new RuntimeException('descendant_survived');
            }
        }
    }
    echo json_encode(['mode' => $mode, 'observer_lock_still_held' => true, 'backend_gone' => $backend === false,
        'transport' => 'none', 'linux_approved' => false], JSON_THROW_ON_ERROR)."\n";
} catch (Throwable) {
    fwrite(STDERR, "native_preflight_failed; inspect only synthetic unit/evidence\n");
    exit(1);
}
