<?php

namespace App\Services\Operations;

use App\Services\FileSearch\FileSearchCoordinationException;
use App\Services\FileSearch\FileSearchTrial;
use App\Services\FileSearch\OperationalPolicy;
use Closure;
use Symfony\Component\Process\Process;
use Throwable;

/** Per-command opt-in. Nothing is loaded by config files, FPM or config:cache. */
final class SupervisedTrialRuntime
{
    private const SETTINGS = '/etc/stateoftheart/supervised-trial.json';

    /** @var array<string,mixed>|null */
    private ?array $settings = null;

    private ?string $digest = null;

    public static function closeDefaults(): void
    {
        config(['file_search.allow_real' => false, 'file_search.api_key' => '',
            'file_search.provider_project_key' => null, 'file_search.operational_policy' => OperationalPolicy::defaults(),
            'gemini.allow_real' => false, 'gemini.api_key' => '',
            'file_search.profile.limits.connect_timeout_seconds' => 10,
            'file_search.profile.limits.request_timeout_seconds' => 45]);
    }

    /** Pure schema/policy validation, not an activation or permission.
     * @param  array<string,mixed>  $settings
     * @return array<string,mixed>
     */
    public static function validate(array $settings, string $release): array
    {
        if (array_keys($settings) !== ['version', 'enabled', 'fpm_verified_release', 'provider_project_key', 'policy']
            || $settings['version'] !== 1 || $settings['enabled'] !== true
            || preg_match('/\A[a-f0-9]{40}\z/', $release) !== 1 || $settings['fpm_verified_release'] !== $release) {
            throw new FileSearchCoordinationException('trial_runtime_closed');
        }
        try {
            $policy = OperationalPolicy::configured($settings['provider_project_key'], $settings['policy']);
        } catch (\LogicException) {
            throw new FileSearchCoordinationException('trial_runtime_policy');
        }
        $expected = array_replace(OperationalPolicy::inventorySimulation(), [
            'min_request_interval_seconds' => 20, 'max_requests_per_window' => 126,
            'request_window_seconds' => 15000, 'document_window_seconds' => 600,
            'preparation_window_seconds' => 7200, 'cleanup_request_reserve' => 40,
            'max_input_bytes' => $policy['max_input_bytes']]);
        if ($policy !== $expected) {
            throw new FileSearchCoordinationException('trial_runtime_policy');
        }

        return [...$settings, 'policy' => $policy];
    }

    /** @template T
     * @param  Closure():T  $work
     * @return T
     */
    public function within(Closure $work): mixed
    {
        if ($this->settings !== null) {
            throw new FileSearchCoordinationException('trial_runtime_already_active');
        }
        self::closeDefaults();
        try {
            $this->platform();
            $settings = $this->read();
            $this->settings = $settings;
            $this->digest = hash('sha256', SupervisedTrialPacket::json($settings));
            config(['file_search.allow_real' => true, 'file_search.provider_project_key' => $settings['provider_project_key'],
                'file_search.operational_policy' => $settings['policy'],
                'file_search.profile.limits.connect_timeout_seconds' => 5,
                'file_search.profile.limits.request_timeout_seconds' => 15]);

            return $work();
        } finally {
            $this->settings = null;
            $this->digest = null;
            self::closeDefaults();
        }
    }

    public function assertActive(): void
    {
        $this->platform();
        if ($this->settings === null || $this->digest === null
            || ! hash_equals($this->digest, hash('sha256', SupervisedTrialPacket::json($this->read())))
            || config('file_search.allow_real') !== true || config('gemini.allow_real') !== false
            || config('file_search.provider_project_key') !== $this->settings['provider_project_key']
            || config('file_search.operational_policy') !== $this->settings['policy']) {
            throw new FileSearchCoordinationException('trial_runtime_closed');
        }
    }

    /** No credential is ever assigned to Laravel configuration or serialized state. */
    public function apiKey(): string
    {
        $this->assertActive();
        app(FileSearchTrial::class)->assertSignedEnvironment();
        $path = $this->credentialPath();
        $bytes = @file_get_contents($path, false, null, 0, 258);
        $key = $bytes === false ? '' : rtrim($bytes, "\r\n");
        if (preg_match('/\A[\x21-\x7e]{8,256}\z/', $key) !== 1) {
            throw new FileSearchCoordinationException('trial_credentials_unavailable');
        }

        return $key;
    }

    private function platform(): void
    {
        if (PHP_OS_FAMILY !== 'Linux' || PHP_SAPI !== 'cli' || ! app()->environment('production')
            || ! function_exists('posix_geteuid') || posix_geteuid() === 0
            || (posix_getpwuid(posix_geteuid())['name'] ?? null) !== 'stateoftheart-worker'
            || (posix_getgrgid(posix_getegid())['name'] ?? null) !== 'stateoftheart-runtime') {
            throw new FileSearchCoordinationException('trial_runtime_environment');
        }
    }

    /** @return array<string,mixed> */
    private function read(): array
    {
        try {
            foreach (['/etc', '/etc/stateoftheart', self::SETTINGS] as $path) {
                clearstatcache(true, $path);
                $stat = lstat($path);
                if ($stat === false || $stat['uid'] !== 0 || ($stat['mode'] & 0022) !== 0
                    || is_link($path) || realpath($path) !== $path || is_writable($path)) {
                    throw new FileSearchCoordinationException('trial_runtime_file');
                }
            }
            if (! is_file(self::SETTINGS) || (fileperms(self::SETTINGS) & 0007) !== 0 || filesize(self::SETTINGS) > 16384) {
                throw new FileSearchCoordinationException('trial_runtime_file');
            }
            $base = realpath(base_path());
            if ($base === false || preg_match('~\A/var/www/stateoftheart/releases/([a-f0-9]{40})\z~', $base, $match) !== 1
                || realpath(storage_path()) !== '/var/www/stateoftheart/shared/storage') {
                throw new FileSearchCoordinationException('trial_runtime_release');
            }
            $settings = json_decode((string) file_get_contents(self::SETTINGS), true, 32, JSON_THROW_ON_ERROR);
            if (! is_array($settings)) {
                throw new FileSearchCoordinationException('trial_runtime_file');
            }

            return self::validate($settings, $match[1]);
        } catch (Throwable) {
            throw new FileSearchCoordinationException('trial_runtime_configuration');
        }
    }

    private function credentialPath(): string
    {
        $source = '/etc/stateoftheart/gemini-api-key';
        clearstatcache(true, $source);
        $stat = @lstat($source);
        if ($stat === false || $stat['uid'] !== 0 || $stat['gid'] !== 0 || ($stat['mode'] & 0777) !== 0600
            || ! is_file($source) || is_link($source) || realpath($source) !== $source
            || is_readable($source) || is_writable($source)) {
            throw new FileSearchCoordinationException('trial_credentials_unavailable');
        }
        $directory = (string) getenv('CREDENTIALS_DIRECTORY');
        $cgroup = @file_get_contents('/proc/self/cgroup');
        if ($cgroup === false || preg_match('~^0::/(?:[^\n]+/)?(stateoftheart-(?:(?:document|science)@[1-9][0-9]*|trial-[a-f0-9]{24})\.service)$~m', $cgroup, $match) !== 1
            || $directory !== '/run/credentials/'.$match[1] || realpath($directory) !== $directory) {
            throw new FileSearchCoordinationException('trial_credentials_unavailable');
        }
        $path = $directory.'/gemini-api-key';
        clearstatcache(true, $path);
        if (! is_file($path) || is_link($path) || realpath($path) !== $path || ! is_readable($path) || is_writable($path)
            || filesize($path) < 8 || filesize($path) > 258) {
            throw new FileSearchCoordinationException('trial_credentials_unavailable');
        }

        // systemd 255 grants a named UID ACL: 0440/0550 mask bits are not group access.
        $this->credentialAcl($directory, directory: true);
        $this->credentialAcl($path, directory: false);

        return $path;
    }

    private function credentialAcl(string $path, bool $directory): void
    {
        try {
            clearstatcache(true, $path);
            $stat = lstat($path);
            if ($stat === false || is_link($path) || realpath($path) !== $path
                || ! is_readable($path) || is_writable($path)) {
                throw new FileSearchCoordinationException('trial_credentials_acl');
            }
            // Metadata only, no shell or credential contents. A missing tool/query fails closed.
            $acl = new Process(['/usr/bin/getfacl', '--numeric', '--omit-header', '--absolute-names', '--no-effective', '--', $path],
                env: ['LC_ALL' => 'C']);
            $acl->setTimeout(1)->mustRun();
            if ($acl->getErrorOutput() !== '') {
                throw new FileSearchCoordinationException('trial_credentials_acl');
            }
            self::assertCredentialAcl($stat, $acl->getOutput(), posix_geteuid(), $directory);
        } catch (Throwable) {
            throw new FileSearchCoordinationException('trial_credentials_acl');
        }
    }

    /** Pure check of getfacl -c -n -E output and lstat metadata; never reads a key.
     * Only the native root-owned ACL layout is supported, not the ownership fallback.
     *
     * @param  array{uid:int,gid:int,mode:int}  $stat
     */
    public static function assertCredentialAcl(array $stat, string $acl, int $workerUid, bool $directory = false): void
    {
        if ($workerUid <= 0 || $stat['uid'] !== 0 || $stat['gid'] !== 0
            || $stat['mode'] !== ($directory ? 0040550 : 0100440) || strlen($acl) > 4096) {
            throw new FileSearchCoordinationException('trial_credentials_acl');
        }
        $entries = [];
        foreach (explode("\n", trim($acl, "\n")) as $line) {
            if (preg_match('/\A(user|group|mask|other):([0-9]*):([r-][w-][x-])\z/', $line, $match) !== 1) {
                throw new FileSearchCoordinationException('trial_credentials_acl');
            }
            $key = $match[1].':'.$match[2];
            if (array_key_exists($key, $entries)) {
                throw new FileSearchCoordinationException('trial_credentials_acl');
            }
            $entries[$key] = $match[3];
        }
        $read = $directory ? 'r-x' : 'r--';
        $expected = ['user:' => $read, 'user:'.$workerUid => $read,
            'group:' => '---', 'mask:' => $read, 'other:' => '---'];
        ksort($entries);
        ksort($expected);
        if ($entries !== $expected) {
            throw new FileSearchCoordinationException('trial_credentials_acl');
        }
    }
}
