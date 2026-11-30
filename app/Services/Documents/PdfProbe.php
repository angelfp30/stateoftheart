<?php

namespace App\Services\Documents;

use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

class PdfProbe
{
    public function executable(): string|false
    {
        return (new PhpExecutableFinder)->find(false);
    }

    /** @return array<string, mixed> */
    public function inspect(string $path): array
    {
        $failure = ['structure' => 'inconclusive', 'text_diagnostic' => 'error',
            'reason' => 'local_worker_failed', 'gemini_processing' => 'not_tested'];
        $binary = $this->executable();
        $maxBytes = (int) config('documents.max_file_size_kb') * 1024;
        $memory = (int) config('documents.probe.memory_limit_mb');
        $decode = (int) config('documents.probe.max_decoded_stream_bytes');
        $depth = (int) config('documents.probe.max_nesting_depth');
        $timeout = (float) config('documents.probe.timeout_seconds');
        if ($binary === false || min($maxBytes, $memory, $decode, $depth, $timeout) <= 0) {
            return array_replace($failure, ['reason' => 'local_configuration_error']);
        }

        try {
            // Arguments are passed as an array; filenames are never shell commands.
            $process = new Process([$binary, '-d', 'memory_limit='.$memory.'M',
                '-d', 'display_errors=stderr', '-d', 'log_errors=0', base_path('tools/pdf_probe.php'), '--worker',
                $path, (string) $maxBytes, (string) $decode, (string) $depth, (string) max(0, $timeout - 1)], base_path(), null, null, $timeout);
            $process->run();
            if (! $process->isSuccessful()
                && preg_match('/Allowed memory size of \d+ bytes exhausted/', $process->getErrorOutput()) === 1) {
                // Classify only a known PHP diagnostic; never expose raw stderr.
                return array_replace($failure, ['reason' => 'local_memory_limit']);
            }
            $result = json_decode($process->getOutput(), true);
            if (! $process->isSuccessful() || ! is_array($result)
                || ! in_array($result['structure'] ?? null, ['valid_by_local_parser', 'invalid', 'inconclusive', 'not_checked'], true)
                || ! in_array($result['text_diagnostic'] ?? null, ['recovered', 'not_recovered', 'error', 'not_checked'], true)) {
                return $failure;
            }

            return $result;
        } catch (ProcessTimedOutException) {
            return array_replace($failure, ['reason' => 'local_timeout']);
        } catch (Throwable) {
            return $failure;
        }
    }
}
