<?php

namespace App\Services\Documents;

use RuntimeException;

final class PrivateDocumentStream
{
    /** @var resource|null */
    private mixed $stream;

    /** @param resource $stream */
    public function __construct(mixed $stream, private ProjectFileLease $lease)
    {
        $this->stream = $stream;
    }

    public function send(): void
    {
        $previous = ignore_user_abort(true);
        try {
            while (is_resource($this->stream) && ! feof($this->stream)) {
                $chunk = fread($this->stream, 65536);
                if ($chunk === false) {
                    throw new RuntimeException('Private download interrupted.');
                }
                echo $chunk;
                if (PHP_SAPI !== 'cli') {
                    if (ob_get_level() > 0) {
                        @ob_flush();
                    } flush();
                }
                if (connection_aborted()) {
                    break;
                }
            }
        } finally {
            $this->close();
            // Restoring abort handling on an already disconnected client may terminate
            // PHP immediately, bypassing outer response cleanup. Let this request finish.
            if (! connection_aborted()) {
                ignore_user_abort((bool) $previous);
            }
        }
    }

    public function close(): void
    {
        $stream = $this->stream;
        $this->stream = null;
        try {
            if (is_resource($stream)) {
                fclose($stream);
            }
        } finally {
            $this->lease->release();
        }
    }

    public function __destruct()
    {
        $this->close();
    }
}
