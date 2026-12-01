<?php

use App\Services\Operations\WebAnalysisApproval;
use Symfony\Component\Process\Process;

// Shell protocol tests with stubs, not evidence of native systemd/cgroup termination.
test('finite host supervisor routes fixed units and attempts all stops on failure', function (string $scenario) {
    $bash = PHP_OS_FAMILY === 'Windows' ? 'C:/Program Files/Git/bin/bash.exe' : '/bin/bash';
    expect(is_file($bash))->toBeTrue();
    $directory = sys_get_temp_dir().'/sota-web-supervisor-'.bin2hex(random_bytes(8));
    mkdir($directory, 0700);
    $stubs = <<<'BASH'
realpath() { printf '%s\n' "$1"; }
flock() { :; }
sleep() { :; }
cat() {
  if [[ "$1" == /proc/sys/kernel/random/uuid ]]; then
    printf '01234567-89ab-cdef-0123-456789abcdef\n'
  else command cat "$@"; fi
}
systemctl() {
  local unit="${5:-}"
  if [[ "$1" == show ]]; then
    case "$4" in
      InvocationID) if [[ "$SCENARIO" == replaced-invocation && -f "$TEST_ROOT/stopped" ]]; then printf 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb'; else printf 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'; fi ;;
      ControlGroup) printf '/system.slice/stateoftheart-unit-fixture' ;;
      Result) if [[ "$SCENARIO" == expected-kill && -f "$TEST_ROOT/stopped" ]]; then printf signal; else printf success; fi ;;
      ExecMainStatus) if [[ "$SCENARIO" == expected-kill && -f "$TEST_ROOT/stopped" ]]; then printf 9; else printf 0; fi ;;
      ActiveState) if [[ "$unit" == *document* && -f "$TEST_ROOT/unexpected" ]]; then printf failed; elif [[ "$unit" == *document* && -f "$TEST_ROOT/stopped" && "$SCENARIO" == expected-kill ]]; then printf failed; elif [[ -f "$TEST_ROOT/$unit.active" ]]; then printf active; else printf inactive; fi ;;
      MainPID) printf 0 ;;
      WorkingDirectory) printf '%s' "$APP" ;;
      BindsTo) printf '%s' "$SUPERVISOR" ;;
      *) return 9 ;;
    esac
  elif [[ "$1" == start ]]; then
    printf 'start:%s\n' "$2" >> "$TEST_ROOT/actions"
    if [[ "$SCENARIO" == start-failure && "$2" == *science* ]]; then return 1; fi
    touch "$TEST_ROOT/$2.active"
  elif [[ "$1" == stop ]]; then
    printf 'stop:%s\n' "$2" >> "$TEST_ROOT/actions"
    if [[ "$SCENARIO" == step-failure && "$2" == *trial-* ]]; then return 1; fi
    if [[ "$2" == *document* ]]; then touch "$TEST_ROOT/stopped"; fi
    rm -f "$TEST_ROOT/$2.active"
  else return 9; fi
}
systemd-run() {
  local n=0
  if [[ -f "$TEST_ROOT/counter" ]]; then n=$(command cat "$TEST_ROOT/counter"); fi
  printf '%s' "$((n+1))" > "$TEST_ROOT/counter"
  if [[ "$SCENARIO" == unexpected-failure && "$n" == 3 ]]; then touch "$TEST_ROOT/unexpected"; fi
  if [[ "$SCENARIO" == step-failure && "$n" == 3 ]]; then printf halt; return 1; fi
  case "$n" in 0) printf wait;; 1) printf document;; 2) printf busy;; 3) printf science;; 4) printf busy;; 5) printf done;; *) return 9;; esac
}
BASH;
    $script = file_get_contents(dirname(__DIR__, 2).'/ops/supervise-web-analysis.sh');
    $script = str_replace('exec 9>/run/stateoftheart-web-analysis.lock', 'exec 9>"$TEST_ROOT/host.lock"', $script);
    file_put_contents($directory.'/supervisor.sh', "#!/bin/bash\n".$stubs."\n".$script);
    try {
        $process = new Process([$bash, $directory.'/supervisor.sh', '42'], env: [
            'TEST_ROOT' => str_replace('\\', '/', $directory), 'SCENARIO' => $scenario,
            'TRIAL_RELEASE_SHA' => str_repeat('a', 40), 'TRIAL_AUTHORIZATION_SHA256' => str_repeat('b', 64),
        ]);
        $process->setTimeout(10)->run();
        $actions = file_get_contents($directory.'/actions');
        expect($process->getExitCode())->toBe(in_array($scenario, ['success', 'expected-kill'], true) ? 0 : 1)
            ->and($actions)->toContain('start:stateoftheart-document@42.service', 'stop:stateoftheart-document@42.service', 'stop:stateoftheart-science@42.service')
            ->and($actions)->not->toContain('sudo', 'recover');
        if (in_array($scenario, ['unexpected-failure', 'replaced-invocation'], true)) {
            expect($actions)->not->toContain('start:stateoftheart-science@42.service');
        }
        if (in_array($scenario, ['success', 'expected-kill'], true)) {
            expect($actions)->toContain('start:stateoftheart-science@42.service')
                ->and($process->getOutput())->toBe("products_verified run=42\n");
        }
    } finally {
        foreach (glob($directory.'/*') as $file) {
            unlink($file);
        }
        rmdir($directory);
    }
})->with(['success', 'expected-kill', 'replaced-invocation', 'unexpected-failure', 'start-failure', 'step-failure']);

test('web approval rejects FPM journal access without blocking the administrative worker', function (string $sapi, bool $read, bool $write, bool $accepted) {
    $guard = new ReflectionMethod(WebAnalysisApproval::class, 'assertJournalIsolation');
    if (! $accepted) {
        expect(fn () => $guard->invoke(null, $sapi, $read, $write))->toThrow(RuntimeException::class, 'web_journal_exposed');
    } else {
        $guard->invoke(null, $sapi, $read, $write);
        expect(true)->toBeTrue();
    }
})->with([
    ['fpm-fcgi', false, false, true],
    ['fpm-fcgi', true, false, false],
    ['fpm-fcgi', false, true, false],
    ['fpm-fcgi', true, true, false],
    ['cli', true, true, true],
]);
