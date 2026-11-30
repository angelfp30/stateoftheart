<?php

namespace App\Services\Operations;

use App\Support\TestingDatabaseGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Local CLI boundary, not a scientific coordinator or authority. */
final class ExperimentalCorpusFiles
{
    public static function guard(): void
    {
        Http::preventStrayRequests();
        if (app()->environment('testing')) {
            TestingDatabaseGuard::assertSafe(app());
        } elseif (config('database.default') !== 'pgsql'
            || config('database.connections.pgsql.database') !== 'stateoftheart_experiment'
            || DB::selectOne('select current_database() as name')->name !== 'stateoftheart_experiment'
            || DB::selectOne('select current_user as name')->name !== 'stateoftheart_experiment') {
            throw new RuntimeException('experimental_database_required');
        }
        if (! app()->environment('testing') && (! preg_match('~\A/var/www/stateoftheart-experiment/releases/[a-f0-9]{40}\z~', (string) realpath(base_path()))
            || realpath(storage_path()) !== '/var/www/stateoftheart-experiment/shared/storage')) {
            throw new RuntimeException('experimental_paths_required');
        }
    }

    public static function directory(string $path): string
    {
        $real = realpath($path);
        $private = realpath(storage_path('app/private'));
        if ($real === false || $private === false || ! is_dir($real) || is_link($path)
            || ! str_starts_with(str_replace('\\', '/', $real).'/', str_replace('\\', '/', $private).'/')
            || (PHP_OS_FAMILY === 'Linux' && (fileperms($real) & 0007) !== 0)) {
            throw new RuntimeException('private_directory_required');
        }

        return $real;
    }

    public static function output(string $path): string
    {
        $parent = self::directory(dirname($path));
        if ($path === '' || in_array(basename($path), ['.', '..'], true) || file_exists($path) || is_link($path)) {
            throw new RuntimeException('new_private_output_required');
        }

        return $parent.DIRECTORY_SEPARATOR.basename($path);
    }

    /** @param array<string,mixed> $record */
    public static function progress(string $directory, array $record): void
    {
        $bytes = SupervisedTrialPacket::json($record)."\n";
        $stream = fopen($directory.'/progress.jsonl', 'ab');
        if ($stream === false) {
            throw new RuntimeException('progress_unavailable');
        }
        try {
            if (fwrite($stream, $bytes) !== strlen($bytes) || ! fflush($stream) || ! fsync($stream)) {
                throw new RuntimeException('progress_write');
            }
        } finally {
            fclose($stream);
        }
    }
}
