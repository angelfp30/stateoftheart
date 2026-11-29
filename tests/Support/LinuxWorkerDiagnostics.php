<?php

namespace Tests\Support;

use App\Services\FileSearch\FileSearchCoordinationException;
use Throwable;

/** CI-only allowlist. Never serialize exception messages, arguments or job payloads. */
final class LinuxWorkerDiagnostics
{
    public static function exception(Throwable $exception): array
    {
        $message = '[redacted]';
        // These fixed reasons contain no request data. Unknown reasons stay redacted.
        if ($exception instanceof FileSearchCoordinationException && in_array($exception->reason, [
            'store_preparation_blocked', 'trial_worker_job_profile', 'trial_worker_scope',
            'trial_authorization_invalid', 'trial_authorization_substituted', 'trial_fictitious_authority',
            'trial_linux_not_approved', 'trial_authority',
        ], true)) {
            $message = $exception->reason;
        } elseif (str_contains($exception->getMessage(), 'Permission denied')) {
            $message = '[redacted: permission denied]';
        } elseif (str_contains($exception->getMessage(), 'Read-only file system')) {
            $message = '[redacted: read-only file system]';
        } elseif (str_contains($exception->getMessage(), 'No such file or directory')) {
            $message = '[redacted: missing file or directory]';
        }

        $chain = [];
        $current = $exception;
        // Wrappers without a previous exception cannot be unwound by this harness.
        for ($i = 0; $current !== null && $i < 3; $i++, $current = $current->getPrevious()) {
            $chain[] = ['class' => self::symbol(get_class($current)),
                'file' => self::source($current->getFile()), 'line' => $current->getLine()];
        }
        $trace = [];
        foreach (array_slice($exception->getTrace(), 0, 8) as $frame) {
            $trace[] = ['file' => self::source($frame['file'] ?? ''), 'line' => $frame['line'] ?? null,
                'class' => self::symbol($frame['class'] ?? ''),
                'function' => self::symbol($frame['function'] ?? '')];
        }

        return ['class' => self::symbol(get_class($exception)), 'message' => $message,
            'file' => self::source($exception->getFile()), 'line' => $exception->getLine(),
            'chain' => $chain, 'trace' => $trace];
    }

    private static function source(string $file): string
    {
        $root = str_replace('\\', '/', dirname(__DIR__, 2)).'/';
        $file = str_replace('\\', '/', $file);
        if (! str_starts_with($file, $root)) {
            return '[external]';
        }
        $relative = substr($file, strlen($root));

        return preg_match('~\A(?:app|tests|vendor|bootstrap|config)/[A-Za-z0-9_./-]+\.php\z~', $relative) === 1
            && ! in_array('..', explode('/', $relative), true) ? $relative : '[redacted]';
    }

    private static function symbol(string $symbol): string
    {
        return preg_match('/\A[A-Za-z_\\\\][A-Za-z0-9_\\\\]*\z/', $symbol) === 1 ? $symbol : '[redacted]';
    }
}
