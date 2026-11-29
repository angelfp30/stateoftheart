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

    /** The established marker is primary. Never throw a diagnostic error into Laravel. */
    public static function publish(Throwable $exception, string $marker, array $context, bool $startup = false): void
    {
        try {
            $diagnostic = self::exception($exception);
        } catch (Throwable) {
            $diagnostic = ['class' => self::symbol(get_class($exception)),
                'message' => '[redacted: diagnostic serialization failed]',
                'file' => self::source($exception->getFile()), 'line' => $exception->getLine()];
        }
        $row = ['event' => $startup ? 'fixture_error' : 'job_exception', 'monotonic' => hrtime(true) / 1e9,
            'wall' => microtime(true), 'pid' => getmypid(), 'exception' => $diagnostic,
            'run_id' => (int) ($context['run_id'] ?? 0), 'job_id' => (int) ($context['job_id'] ?? 0),
            'transport' => 'http_fake', 'linux_approved' => false];
        if ($startup) {
            $row['phase'] = in_array($context['phase'] ?? null, ['bootstrap', 'descriptor', 'configuration',
                'scientific-clock', 'fake-provider', 'http-fake', 'authorization', 'boot-query'], true)
                ? $context['phase'] : '[redacted]';
        }
        $bytes = json_encode($row, JSON_THROW_ON_ERROR)."\n";
        try {
            if (@file_put_contents($marker, $bytes, FILE_APPEND | LOCK_EX) === strlen($bytes)) {
                return;
            }
        } catch (Throwable) {
            // The original sanitized record survives a warning converted to ErrorException.
        }
        fwrite(STDERR, ($startup ? 'SOTA_BOOT_FAILURE ' : 'SOTA_JOB_EXCEPTION ').$bytes);
    }

    /** Observer-only export. A failure must preserve the cause through sanitized stderr. */
    public static function persist(array $record, string $destination): bool
    {
        $bytes = json_encode($record, JSON_THROW_ON_ERROR)."\n";
        try {
            if (@file_put_contents($destination, $bytes, FILE_APPEND | LOCK_EX) === strlen($bytes)) {
                return true;
            }
        } catch (Throwable) {
            // Do not replace an assertion/job exception with a secondary filesystem error.
        }
        fwrite(STDERR, 'SOTA_EVIDENCE_PERSIST_FAILED '.$bytes);

        return false;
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
