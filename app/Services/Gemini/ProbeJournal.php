<?php

namespace App\Services\Gemini;

use Illuminate\Support\Str;
use RuntimeException;

final class ProbeJournal
{
    /** @var resource|null */
    private $lock = null;

    private string $directory;

    /** @var array<string, mixed> */
    public array $data = [];

    public function open(?string $id = null): void
    {
        if ($this->lock !== null) {
            throw new RuntimeException('Probe journal is already open.');
        }
        $id ??= (string) Str::uuid();
        if (! Str::isUuid($id) || strtolower($id) !== $id) {
            throw new RuntimeException('Invalid probe identifier.');
        }
        $root = (string) config('gemini.root');
        if (! is_dir($root) && ! mkdir($root, 0700, true)) {
            throw new RuntimeException('Cannot create private probe directory.');
        }
        $this->directory = $root.DIRECTORY_SEPARATOR.$id;
        if (is_link($root) || is_link($this->directory)) {
            throw new RuntimeException('Linked probe directories are not allowed.');
        }
        $existing = is_dir($this->directory);
        if (! $existing && ! mkdir($this->directory, 0700)) {
            throw new RuntimeException('Cannot create probe journal.');
        }
        foreach (['probe.lock', 'manifest.json'] as $name) {
            if (is_link($this->directory.DIRECTORY_SEPARATOR.$name)) {
                throw new RuntimeException('Linked probe files are not allowed.');
            }
        }
        $lock = fopen($this->directory.'/probe.lock', 'c+b');
        if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
            if (is_resource($lock)) {
                fclose($lock);
            }
            throw new RuntimeException('This probe is busy.');
        }
        $this->lock = $lock;
        if ($existing) {
            if (! is_file($this->directory.'/manifest.json') || ! is_readable($this->directory.'/manifest.json')) {
                $this->close();
                throw new RuntimeException('Existing probe directory has no readable manifest.');
            }
            $body = file_get_contents($this->directory.'/manifest.json');
            $data = $body === false ? null : json_decode($body, true);
            if (! is_array($data) || ($data['id'] ?? null) !== $id || ($data['version'] ?? null) !== 1) {
                $this->close();
                throw new RuntimeException('Invalid journal; no remote actions authorized.');
            }
            $this->data = $data;
        } else {
            $this->data = ['version' => 1, 'id' => $id, 'state' => 'prepared', 'mode' => 'simulation',
                'created_at' => gmdate('c'), 'stores' => [], 'uploads' => [], 'results' => [],
                'requests' => 0, 'generations' => 0, 'reserved_usd' => 0.0, 'incidents' => [], 'inflight' => null];
            $this->save();
        }
    }

    public function save(): void
    {
        $body = json_encode($this->data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        $key = config('gemini.api_key');
        if (is_string($key) && $key !== '') {
            $body = str_replace($key, '[REDACTED]', $body);
        }
        $body = preg_replace('/AIza[0-9A-Za-z_-]{20,}/', '[REDACTED]', $body) ?? throw new RuntimeException('Redaction failed.');
        $temp = $this->directory.'/manifest-'.Str::random(12).'.tmp';
        if (file_put_contents($temp, $body."\n", LOCK_EX) === false || ! rename($temp, $this->directory.'/manifest.json')) {
            throw new RuntimeException('Cannot commit probe journal; stop before more remote requests.');
        }
    }

    public function fixture(string $name, string $bytes): void
    {
        if (! preg_match('/^[a-z-]+$/D', $name)) {
            throw new RuntimeException('Invalid synthetic fixture.');
        }
        $path = $this->directory.'/'.$name.'.pdf';
        if (is_link($path)) {
            throw new RuntimeException('Linked synthetic fixtures are not allowed.');
        }
        if (file_exists($path)) {
            if (hash_file('sha256', $path) !== hash('sha256', $bytes)) {
                throw new RuntimeException('Synthetic fixture changed; upload blocked.');
            }
        } elseif (file_put_contents($path, $bytes, LOCK_EX) !== strlen($bytes)) {
            throw new RuntimeException('Cannot write synthetic fixture.');
        }
    }

    public function close(): void
    {
        if (is_resource($this->lock)) {
            flock($this->lock, LOCK_UN);
            fclose($this->lock);
        }
        $this->lock = null;
    }

    public function __destruct()
    {
        $this->close();
    }
}
