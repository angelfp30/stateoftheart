<?php

namespace App\Services\FileSearch;

use Illuminate\Support\Facades\DB;
use stdClass;

final class FileSearchProviderLock
{
    /** @var array<string, object> */
    private static array $held = [];

    private function key(#[\SensitiveParameter] string $provider): string
    {
        if (! OperationalPolicy::validProjectKey($provider)) {
            throw new FileSearchCoordinationException('invalid_provider');
        }

        return storage_path(app()->environment('testing') ? 'framework/testing/file-search-locks/' : 'app/private/file-search-locks/')
            .hash('sha256', $provider).'.lock';
    }

    public function acquire(#[\SensitiveParameter] string $provider): FileSearchProviderLease
    {
        if (DB::transactionLevel() !== 0) {
            throw new FileSearchCoordinationException('independent_transaction_required');
        }
        $key = $this->key($provider);
        if (isset(self::$held[$key])) {
            throw new FileSearchCoordinationException('provider_busy');
        }
        $directory = dirname($key);
        if ((! is_dir($directory) && ! @mkdir($directory, 0700, true) && ! is_dir($directory))
            || is_link($directory) || is_link($key)) {
            throw new FileSearchCoordinationException('physical_lock_unavailable');
        }
        $stream = @fopen($key, 'c+b');
        if ($stream === false) {
            throw new FileSearchCoordinationException('physical_lock_unavailable');
        }
        if (! flock($stream, LOCK_EX | LOCK_NB)) {
            fclose($stream);
            throw new FileSearchCoordinationException('provider_busy');
        }
        $issuer = new stdClass;
        self::$held[$key] = $issuer;

        return new FileSearchProviderLease($stream, $key, $issuer, static function () use ($key): void {
            unset(self::$held[$key]);
        });
    }

    public function assertHeld(#[\SensitiveParameter] string $provider, #[\SensitiveParameter] FileSearchProviderLease $lease): void
    {
        $key = $this->key($provider);
        if (! isset(self::$held[$key]) || ! $lease->belongsTo($key, self::$held[$key])) {
            throw new FileSearchCoordinationException('physical_lock_required');
        }
    }

    /** Gateway boundary: a database token alone does not prove process ownership. */
    public function assertCurrentProcess(#[\SensitiveParameter] string $provider): void
    {
        if (! isset(self::$held[$this->key($provider)])) {
            throw new FileSearchCoordinationException('physical_lock_required');
        }
    }

    /** @template T
     * @param  callable(FileSearchProviderLease): T  $operation
     * @return T
     */
    public function exclusive(#[\SensitiveParameter] string $provider, #[\SensitiveParameter] callable $operation): mixed
    {
        $lease = $this->acquire($provider);
        try {
            return $operation($lease);
        } finally {
            $lease->release();
        }
    }
}
