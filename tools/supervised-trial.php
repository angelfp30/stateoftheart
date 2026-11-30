<?php

// Offline entrypoint: autoload and static scientific configuration only. Never load dotenv/kernel.
use App\Services\Operations\SupervisedTrialPacket as Packet;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;

require dirname(__DIR__).'/vendor/autoload.php';
$container = new Container;
Container::setInstance($container);
$container->instance('config', new Repository(['scientific' => require dirname(__DIR__).'/config/scientific.php']));
try {
    $action = $argv[1] ?? '';
    $path = $argv[2] ?? '';
    $options = [];
    for ($i = 3; $i < $argc; $i += 2) {
        if (! str_starts_with($argv[$i], '--') || ! isset($argv[$i + 1]) || isset($options[$argv[$i]])) {
            throw new RuntimeException('arguments');
        }
        $options[$argv[$i]] = $argv[$i + 1];
    }
    if (! in_array($action, ['inspect', 'verify', 'sign'], true)
        || array_diff(array_keys($options), ['--expect-sha256', '--fixture', '--archive', '--authority', '--pin', '--envelope', '--key', '--out', '--approval']) !== []
        || ! in_array($options['--fixture'] ?? 'no', ['yes', 'no'], true)
        || ! in_array($options['--archive'] ?? 'no', ['yes', 'no'], true)) {
        throw new RuntimeException('arguments');
    }
    $packet = Packet::read($path);
    $fixture = ($options['--fixture'] ?? 'no') === 'yes';
    $archive = ($options['--archive'] ?? 'no') === 'yes';
    if ($archive && $action !== 'verify') {
        throw new RuntimeException('archive_is_verification_only');
    }
    $summary = Packet::validate($packet, new DateTimeImmutable('now'), $fixture, $archive);
    $packetHash = hash('sha256', Packet::json($packet));
    if (! hash_equals($packetHash, $options['--expect-sha256'] ?? '')) {
        throw new RuntimeException('packet_hash');
    }
    if ($action === 'inspect') {
        echo Packet::json([...$summary, 'packet_sha256' => $packetHash,
            'approval' => 'APROBAR '.$summary['run'].' '.$packetHash])."\n";
        exit(0);
    }
    $public = @file_get_contents($options['--authority'] ?? '');
    if ($public === false || ! hash_equals(hash('sha256', $public), $options['--pin'] ?? '')) {
        throw new RuntimeException('authority_pin');
    }
    if ($action === 'verify') {
        $envelope = Packet::read($options['--envelope'] ?? '');
        echo Packet::json([...Packet::verify($packet, $envelope, $public, $options['--pin'], $archive), 'archive_only' => $archive])."\n";
        exit(0);
    }
    if ($action !== 'sign') {
        throw new RuntimeException('action');
    }
    $inRepository = static function (string $path): bool {
        $directory = is_dir($path) ? $path : dirname($path);
        while (true) {
            if (file_exists($directory.'/.git')) {
                return true;
            }
            $parent = dirname($directory);
            if ($parent === $directory) {
                return false;
            }
            $directory = $parent;
        }
    };
    $keyPath = realpath($options['--key'] ?? '');
    $repo = str_replace('\\', '/', realpath(dirname(__DIR__))).'/';
    if ($keyPath === false || $inRepository($keyPath) || str_starts_with(strtolower(str_replace('\\', '/', $keyPath)), strtolower($repo))) {
        throw new RuntimeException('private_key_must_be_outside_repository');
    }
    $password = rtrim((string) fgets(STDIN), "\r\n");
    $envelope = Packet::sign($packet, (string) @file_get_contents($keyPath), $password, $public, $options['--approval'] ?? '', $fixture);
    unset($password);
    $out = $options['--out'] ?? '';
    if ($out === '' || file_exists($out) || realpath(dirname($out)) === false || $inRepository(realpath(dirname($out))) || ! @mkdir($out, 0700)) {
        throw new RuntimeException('new_output_directory_required');
    }
    $bytes = Packet::json($envelope);
    $hash = hash('sha256', $bytes);
    Packet::exclusive($out.'/approved.json', $bytes);
    Packet::exclusive($out.'/approved.sha256', $hash."\n");
    Packet::exclusive($out.'/packet.json', Packet::json($packet));
    Packet::exclusive($out.'/initial-state.jsonl', Packet::json(['authorization' => $hash, 'sequence' => 0,
        'phase' => 'preparation', 'used' => [], 'last_end' => null])."\n");
    echo Packet::json(['run' => $summary['run'], 'authorization_sha256' => $hash, 'fixture' => $fixture])."\n";
} catch (Throwable $error) {
    // Fixed tokens only; never reveal file paths, passphrases or original exceptions.
    $reason = $error instanceof RuntimeException && preg_match('/\A[a-z_]+\z/', $error->getMessage()) ? $error->getMessage() : 'invalid_input';
    fwrite(STDERR, 'supervised_trial_blocked:'.$reason."\n");
    exit(1);
}
