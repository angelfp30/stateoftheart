<?php

use App\Services\Analysis\ScientificProfile;
use App\Services\FileSearch\FileSearchTrialAuthorization;
use App\Services\Operations\SupervisedTrialPacket as Packet;
use Symfony\Component\Process\Process;
use Tests\Support\SupervisedTrialFixtures as F;
use Tests\TestCase;

pest()->extend(TestCase::class);

it('validates seven articles and verifies a fictitious encrypted offline signature', function () {
    $packet = F::packet();
    [$private, $public, $password] = F::keys();
    $envelope = Packet::sign($packet, $private, $password, $public, F::approval($packet), true);
    $summary = Packet::verify($packet, $envelope, $public, hash('sha256', $public));
    expect($summary['documents'])->toBe(7)->and($summary['corpus_bytes'])->toBe(700)
        ->and($summary['budgets']['total'])->toBe(145)->and($summary['preparation_twelve_reads_each_plus_C6_margin'])->toBe(114)
        ->and($envelope['purpose'])->toBe('file-search-fictitious-v1')->and(FileSearchTrialAuthorization::operationallyApproved())->toBeTrue()->and(config('file_search.allow_real'))->toBeFalse();
});

it('rejects changed identity fingerprint budgets timing volume or scientific contract', function (Closure $change) {
    $packet = F::packet();
    $change($packet);
    expect(fn () => Packet::validate($packet, new DateTimeImmutable('now'), true))->toThrow(RuntimeException::class);
})->with([
    'input hash' => [function (&$p) {
        $p['input']['topic'] = 'changed';
    }],
    'duplicate document' => [function (&$p) {
        $p['manifest']['documents'][1]['document_id'] = 1;
    }],
    'underfunded science' => [function (&$p) {
        $p['manifest']['budgets']['science'] = 18;
    }],
    'integrated numeric ceiling' => [function (&$p) {
        $p['manifest']['budgets']['preparation'] = 16000000;
        $p['manifest']['budgets']['total'] = 16000059;
        $p['manifest']['policy']['max_requests_per_preparation'] = 16000000;
        $p['manifest']['policy']['max_requests_per_window'] = 16000040;
    }],
    'volume' => [function (&$p) {
        $p['manifest']['policy']['max_input_bytes'] = 699;
    }],
    'creation too old' => [function (&$p) {
        $p['created_at'] = (new DateTimeImmutable('-6 minutes', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z');
    }],
    'expired' => [function (&$p) {
        $p['manifest']['expires_at'] = $p['manifest']['issued_at'];
    }],
    'pacing' => [function (&$p) {
        $p['manifest']['policy']['min_request_interval_seconds'] = 1;
    }],
    'request bytes' => [function (&$p) {
        $p['manifest']['local_input']['bytes_per_request'] = 375001;
    }],
    'logical bytes' => [function (&$p) {
        $p['manifest']['scientific_profile']['limits']['persisted_bytes']++;
    }],
]);

it('requires individual approval encrypted key password and pinned authority', function () {
    $p = F::packet();
    [$private, $public, $password] = F::keys();
    expect(fn () => Packet::sign($p, $private, $password, $public, 'yes', true))->toThrow(RuntimeException::class, 'individual_approval_required');
    expect(fn () => Packet::sign($p, $private, '', $public, F::approval($p), true))->toThrow(RuntimeException::class, 'encrypted_private_key_required');
    expect(fn () => Packet::sign($p, $private, 'wrong', $public, F::approval($p), true))->toThrow(RuntimeException::class, 'private_key');
    $e = Packet::sign($p, $private, $password, $public, F::approval($p), true);
    expect(fn () => Packet::verify($p, $e, $public, str_repeat('0', 64)))->toThrow(RuntimeException::class, 'envelope_binding');
    $e['signature'] = base64_encode('forged');
    expect(fn () => Packet::verify($p, $e, $public, hash('sha256', $public)))->toThrow(RuntimeException::class, 'envelope_signature');
    $live = $p;
    $live['manifest']['scientific_profile'] = ScientificProfile::providerSnapshot(7, 'live');
    expect(fn () => Packet::sign($live, $private, $password, $public, F::approval($live), false))->toThrow(RuntimeException::class, 'live_authority_not_approved');
});

it('runs the offline CLI without booting Laravel and never replaces output', function () {
    $p = F::packet();
    [$private, $public, $password] = F::keys();
    $root = sys_get_temp_dir().'/sota-offline-'.bin2hex(random_bytes(8));
    mkdir($root, 0700);
    try {
        file_put_contents($root.'/packet.json', Packet::json($p));
        file_put_contents($root.'/key.pem', $private);
        file_put_contents($root.'/authority.pub', $public);
        // Every subprocess must retain the offline tool's own minimal container,
        // regardless of the Laravel application used to construct this fixture.
        file_put_contents($root.'/offline-guard.php', <<<'PHP'
<?php
register_shutdown_function(static function (): void {
    $container = \Illuminate\Container\Container::getInstance();
    if (class_exists(\Illuminate\Foundation\Application::class, false)
        || class_exists(\Dotenv\Dotenv::class, false)
        || $container->bound('db') || $container->bound('http') || $container->bound('env')
        || ! $container->bound('config')
        || array_keys($container->make('config')->all()) !== ['scientific']) {
        fwrite(STDERR, "offline_boundary_violated\n");
        exit(70);
    }
});
PHP);
        $base = [PHP_BINARY, '-d', 'auto_prepend_file='.$root.'/offline-guard.php', dirname(__DIR__, 2).'/tools/supervised-trial.php'];
        $common = [$root.'/packet.json', '--expect-sha256', hash('sha256', Packet::json($p)), '--fixture', 'yes'];
        $process = new Process([...$base, 'inspect', ...$common]);
        $process->mustRun();
        expect(json_decode($process->getOutput(), true)['documents'])->toBe(7);
        $args = [...$base, 'sign', ...$common, '--authority', $root.'/authority.pub', '--pin', hash('sha256', $public),
            '--key', $root.'/key.pem', '--approval', F::approval($p), '--out', $root.'/bundle'];
        $process = new Process($args);
        $process->setInput($password."\n")->mustRun();
        mkdir($root.'/nested-repository', 0700);
        file_put_contents($root.'/nested-repository/.git', 'synthetic git marker');
        file_put_contents($root.'/nested-repository/key.pem', $private);
        $inside = new Process([...$base, 'sign', ...$common, '--authority', $root.'/authority.pub', '--pin', hash('sha256', $public),
            '--key', $root.'/nested-repository/key.pem', '--approval', F::approval($p), '--out', $root.'/forbidden']);
        $inside->setInput($password."\n")->run();
        expect($inside->getExitCode())->toBe(1)->and($inside->getErrorOutput())->toBe("supervised_trial_blocked:private_key_must_be_outside_repository\n");
        unlink($root.'/nested-repository/.git');
        unlink($root.'/nested-repository/key.pem');
        rmdir($root.'/nested-repository');
        $bytes = file_get_contents($root.'/bundle/approved.json');
        $hash = trim(file_get_contents($root.'/bundle/approved.sha256'));
        expect(hash('sha256', $bytes))->toBe($hash)->and(json_decode(file_get_contents($root.'/bundle/initial-state.jsonl'), true))
            ->toBe(['authorization' => $hash, 'sequence' => 0, 'phase' => 'preparation', 'used' => [], 'last_end' => null]);
        $process = new Process([...$base, 'verify', ...$common, '--authority', $root.'/authority.pub', '--pin', hash('sha256', $public), '--envelope', $root.'/bundle/approved.json']);
        $process->mustRun();
        expect(json_decode($process->getOutput(), true)['fixture'])->toBeTrue();
        $process = new Process($args);
        $process->setInput($password."\n")->run();
        expect($process->getExitCode())->toBe(1)->and($process->getErrorOutput())->toBe("supervised_trial_blocked:new_output_directory_required\n")
            ->and(file_get_contents($root.'/bundle/approved.json'))->toBe($bytes);
    } finally {
        foreach (glob($root.'/bundle/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($root.'/bundle')) {
            rmdir($root.'/bundle');
        }
        foreach (glob($root.'/*') as $file) {
            unlink($file);
        }
        rmdir($root);
    }
});
