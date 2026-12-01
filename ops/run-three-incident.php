<?php

// Reviewed run3 operator tool: snapshot uses OLD Laravel as worker; remote mode never boots Laravel.
use App\Models\RunFileSearch;
use App\Services\FileSearch\FileSearchTrialAuthorization;
use App\Services\FileSearch\RunThreeClosureEvidence as Evidence;
use App\Services\Operations\SupervisedTrialPacket as Packet;
use App\Services\Operations\SystemdWorkerBoundary;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

try {
    $mode = $argv[1] ?? '';
    $appPath = realpath($argv[2] ?? '');
    if (PHP_OS_FAMILY !== 'Linux' || PHP_SAPI !== 'cli' || $appPath !== '/var/www/stateoftheart/releases/'.EvidenceSource()) {
        throw new RuntimeException;
    }
    require $appPath.'/vendor/autoload.php';
    require_once __DIR__.'/run-three-evidence.php'; // reviewed installed copy; never downloaded at runtime
    if ($mode === 'snapshot') {
        Evidence::need((posix_getpwuid(posix_geteuid())['name'] ?? '') === 'stateoftheart-worker');
        chdir($appPath);
        $app = require $appPath.'/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        SystemdWorkerBoundary::assertStopped(3, false);
        SystemdWorkerBoundary::assertStopped(3, true);
        $snapshot = DB::transaction(function (): array {
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');

            return Evidence::inspect(RunFileSearch::query()->findOrFail(3));
        });
        echo Packet::json($snapshot), "\n";
        exit(0);
    }
    Evidence::need($mode === 'clean' && posix_geteuid() === 0 && realpath(__DIR__) === '/usr/local/libexec/stateoftheart-run3');
    foreach (['/usr/local', '/usr/local/libexec', __DIR__, __FILE__, __DIR__.'/run-three-evidence.php'] as $part) {
        $stat = lstat($part);
        Evidence::need($stat !== false && $stat['uid'] === 0 && ($stat['mode'] & 0022) === 0 && ! is_link($part));
    }
    $dir = realpath($argv[3] ?? '');
    Evidence::need($dir !== false && str_starts_with($dir, '/etc/stateoftheart/incidents/.run-3-')
        && ! is_link($argv[3]) && fileowner($dir) === 0 && (fileperms($dir) & 0077) === 0);
    $read = static function (string $file) use ($dir): string {
        $path = $dir.'/'.$file;
        Evidence::need(is_file($path) && ! is_link($path) && fileowner($path) === 0 && filesize($path) <= 1048576);

        $bytes = file_get_contents($path);
        Evidence::need($bytes !== false);

        return $bytes;
    };
    $write = static function (string $file, array $value) use ($dir): void {
        $f = @fopen($dir.'/'.$file, 'xb');
        Evidence::need($f !== false);
        try {
            $bytes = Packet::json($value);
            Evidence::need(fwrite($f, $bytes) === strlen($bytes) && fflush($f) && fsync($f));
        } finally {
            fclose($f);
        }
    };
    $container = new Container;
    Container::setInstance($container);
    $container->instance('config', new Repository(['scientific' => require $appPath.'/config/scientific.php']));
    $snapshot = json_decode($read('inspect.json'), true, 64, JSON_THROW_ON_ERROR);
    $packet = json_decode($read('packet.json'), true, 64, JSON_THROW_ON_ERROR);
    $envelope = json_decode($read('approved.json'), true, 64, JSON_THROW_ON_ERROR);
    Evidence::need(hash('sha256', $read('approved.json')) === $snapshot['canonical']['authorization']);
    $authority = Evidence::authority($snapshot, $packet, $envelope, $read('authority.pub'), $read('state.jsonl'),
        FileSearchTrialAuthorization::authoritySha256(), false);
    Evidence::need(readlink('/proc/self/fd/9') === '/run/lock/stateoftheart-trial-install.lock'
        && readlink('/proc/self/fd/8') === '/var/www/stateoftheart/shared/storage/app/private/file-search-locks/'.hash('sha256', $snapshot['provider_project_key']).'.lock');
    Evidence::need(! file_exists($dir.'/authorization.json') && ! file_exists($dir.'/attempt-0.json'));
    $hash = Evidence::digest($snapshot);
    echo 'run3 store=', $snapshot['store'], ' max_requests=', $authority['max_requests'], ' snapshot=', $hash, "\n";
    echo "Solo GET/LIST/DELETE de estas siete identidades; sin retries ni continuacion tras error.\n";
    $phrase = 'DELETE-RUN-3:'.$hash.':'.$authority['max_requests'];
    $tty = fopen('/dev/tty', 'r');
    echo 'Escribe exactamente ', $phrase, ': ';
    Evidence::need($tty !== false);
    $answer = fgets($tty);
    Evidence::need($answer !== false && trim($answer) === $phrase);
    fclose($tty);
    $actor = posix_getpwuid(posix_geteuid());
    Evidence::need($actor !== false);
    $issued = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $authorization = ['run' => 3, 'snapshot_sha256' => $hash, 'actor' => $actor['name'],
        'max_requests' => $authority['max_requests'], 'issued_at' => $issued->format('Y-m-d\TH:i:s.u\Z'),
        'expires_at' => $issued->modify('+1800 seconds')->format('Y-m-d\TH:i:s.u\Z'), 'consent' => $phrase];
    $write('authorization.json', $authorization);
    $keyPath = '/etc/stateoftheart/gemini-api-key';
    Evidence::need(! is_link($keyPath) && is_file($keyPath) && fileowner($keyPath) === 0 && (fileperms($keyPath) & 0777) === 0600);
    Evidence::need(extension_loaded('curl'));
    $keyBytes = file_get_contents($keyPath);
    Evidence::need($keyBytes !== false);
    $credential = trim($keyBytes);
    unset($keyBytes);
    Evidence::need(preg_match('/\A[!-~]{8,256}\z/', $credential) === 1);
    $steps = [];
    $last = $snapshot['next_request_at'] === null ? 0 : (float) (new DateTimeImmutable($snapshot['next_request_at']))->format('U.u');
    $deadline = $issued->getTimestamp() + 1800;
    $send = static function (string $kind, string $resource, array $statuses) use (&$steps, &$last, $snapshot, $authorization, $write, $credential, $deadline): array {
        while (microtime(true) < $last) {
            Evidence::need(microtime(true) + 15 < $deadline);
            usleep(100000);
        }
        Evidence::need(count($steps) < $authorization['max_requests'] && microtime(true) + 15 < $deadline);
        $index = count($steps);
        $at = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z');
        // Durable consumption BEFORE HTTP. An interrupted attempt cannot be replayed.
        $write('attempt-'.$index.'.json', ['index' => $index, 'kind' => $kind, 'resource' => $resource, 'at' => $at]);
        $query = $kind === 'LIST' ? '/documents?pageSize=20' : ($kind === 'DELETE' ? '?force='.($resource === $snapshot['store'] ? 'false' : 'true') : '');
        $method = match ($kind) {
            'GET', 'LIST' => 'GET', 'DELETE' => 'DELETE', default => throw new RuntimeException
        };
        $ch = curl_init('https://generativelanguage.googleapis.com/v1beta/'.$resource.$query);
        $raw = '';
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => ['x-goog-api-key: '.$credential], CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 15,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$raw): int {
                if (strlen($raw) + strlen($chunk) > 1048576) {
                    return 0;
                }
                $raw .= $chunk;

                return strlen($chunk);
            }]);
        $ok = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $ended = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z');
        curl_close($ch);
        // Even failure has durable status/hash/length, but never an echoed secret/body.
        $http = ['kind' => $kind, 'resource' => $resource, 'status' => $status, 'at' => $at, 'ended_at' => $ended,
            'response_sha256' => hash('sha256', $raw), 'response_bytes' => strlen($raw)];
        $write('result-'.$index.'.json', $http);
        Evidence::need($ok !== false && in_array($status, $statuses, true) && microtime(true) <= $deadline);
        $shape = json_decode($raw, false, 64, JSON_THROW_ON_ERROR);
        Evidence::need($shape instanceof stdClass);
        if ($kind === 'LIST' && property_exists($shape, 'documents')) {
            Evidence::need(is_array($shape->documents));
        }
        $body = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        Evidence::need(is_array($body));
        $projection = Evidence::project($body, $status, $kind, $resource, $snapshot);
        unset($raw, $body, $shape);
        $write('evidence-'.$index.'.json', $projection);
        $step = [...$http, 'evidence_sha256' => Evidence::digest($projection)];
        $write('http-'.$index.'.json', $step);
        $steps[] = $step;
        $last = (float) (new DateTimeImmutable($ended))->format('U.u') + 20; // exact pacing after completion
        echo 'request=', $index + 1, ' kind=', $kind, ' status=', $status, "\n";

        return ['status' => $status, 'body' => $projection];
    };
    Evidence::walk($snapshot, $send);
    unset($credential, $send);
    $receipt = ['version' => 1, 'run' => 3, 'snapshot_sha256' => $hash,
        'journal_sha256' => $authority['journal_sha256'], 'authorization_sha256' => Evidence::digest($authorization), 'steps' => $steps];
    Evidence::validate($snapshot, $receipt, $read);
    $write('closure.json', $receipt);
    echo 'closure_sha256=', Evidence::digest($receipt), "\n";
} catch (Throwable) {
    fwrite(STDERR, "run_three_administrative_stop_preserve_evidence_no_retry\n");
    exit(1);
}

function EvidenceSource(): string
{
    return 'f344024109ecb32cb556c0b8e2e21f3774159360';
}
