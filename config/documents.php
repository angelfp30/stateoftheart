<?php

return [
    // Initial local operating limits, not scientific or Gemini requirements.
    'max_file_size_kb' => (int) env('PDF_MAX_FILE_SIZE_KB', 10240),
    'max_files_per_project' => (int) env('PDF_MAX_FILES_PER_PROJECT', 50),
    'max_project_size_kb' => (int) env('PDF_MAX_PROJECT_SIZE_KB', 256000),
    'max_files_per_request' => 1,
    'upload_reservation_ttl_seconds' => (int) env('PDF_UPLOAD_RESERVATION_TTL_SECONDS', 300),

    'probe' => [
        'timeout_seconds' => (float) env('PDF_PROBE_TIMEOUT_SECONDS', 15),
        'memory_limit_mb' => (int) env('PDF_PROBE_MEMORY_LIMIT_MB', 128),
        'max_decoded_stream_bytes' => (int) env('PDF_PROBE_MAX_DECODED_STREAM_BYTES', 16777216),
        'max_nesting_depth' => 128,
    ],
];
