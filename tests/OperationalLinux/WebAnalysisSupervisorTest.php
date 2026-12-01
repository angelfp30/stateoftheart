<?php

use Symfony\Component\Process\Process;

if (PHP_OS_FAMILY !== 'Linux') {
    test('web supervisor native lifecycle requires Ubuntu systemd')->skip('Windows does not certify systemd/cgroups.');

    return;
}

test('web supervisor native lifecycle contains both dependencies and expected SIGKILL transition', function (string $scenario) {
    expect(getenv('GITHUB_ACTIONS'))->toBe('true'); // Refuse running this root fixture on EC2.
    $base = dirname(__DIR__, 2);
    $root = '/run/stateoftheart-web-fixture-'.bin2hex(random_bytes(8));
    $run = function (array $command, int $timeout = 15): string {
        $process = new Process($command);
        $process->setTimeout($timeout)->mustRun();

        return $process->getOutput();
    };
    $run(['sudo', '-n', 'install', '-d', '-o', 'root', '-g', 'root', '-m', '0700', $root]);
    $output = '';
    $process = null;
    try {
        foreach (['tests/Support/web_supervisor_native.sh' => 'test.sh',
            'tests/Support/web_supervisor_native_step.php' => 'step.php',
            'ops/supervise-web-analysis.sh' => 'supervisor.sh',
            'ops/systemd/stateoftheart-web-analysis@.service' => 'supervisor.service'] as $source => $name) {
            // Privileged execution uses only root-owned copies, never a worker-writable script.
            $run(['sudo', '-n', 'install', '-o', 'root', '-g', 'root', '-m', '0700', $base.'/'.$source, $root.'/'.$name]);
        }
        $process = new Process(['sudo', '-n', '/bin/bash', $root.'/test.sh', $scenario]);
        $process->setTimeout(180)->run();
        $output = $process->getOutput().$process->getErrorOutput();
        expect($process->getExitCode())->toBe(0, $output)
            ->and($output)->toContain('native_supervisor_verified scenario='.$scenario.' transport=none database=none', 'synthetic_ledger_acl_isolation_verified');
    } finally {
        if ($process instanceof Process) {
            $output = $process->getOutput().$process->getErrorOutput();
        }
        $evidence = $base.'/storage/framework/testing/linux-operational';
        if (! is_dir($evidence)) {
            mkdir($evidence, 0770, true);
        }
        file_put_contents($evidence.'/observations.jsonl', json_encode([
            'scenario' => 'web-supervisor:'.$scenario, 'native' => true,
            'transport' => 'none', 'database' => 'none', 'output' => substr($output, 0, 24000),
            'linux_approved' => false,
        ], JSON_THROW_ON_ERROR)."\n", FILE_APPEND | LOCK_EX);
        // Exact allowlist, no recursive privileged removal of a computed path.
        foreach (['test.sh', 'step.php', 'supervisor.sh', 'supervisor.service'] as $name) {
            $run(['sudo', '-n', 'rm', '-f', '--', $root.'/'.$name]);
        }
        $run(['sudo', '-n', 'rmdir', '--', $root]);
    }
})->with(['normal', 'loss-document', 'loss-science']);
