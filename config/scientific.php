<?php

// Provider-compatible configuration is not authorization to send. No live opt-in.
return [
    'model' => 'gemini-3.5-flash-lite',
    'accepted_response_models' => ['gemini-3.5-flash-lite'],
    'generation' => ['thinking_level' => 'low', 'thinking_summaries' => 'none'],
    'max_output_tokens' => ['F2.4' => 2048, 'P1' => 8192, 'P2' => 8192, 'P3' => 16384, 'P4' => 16384, 'P5' => 16384, 'P6' => 16384],
    'timing' => ['connect_seconds' => 10, 'http_seconds' => 120, 'job_seconds' => 150,
        'lease_seconds' => 180, 'retry_after_seconds' => 210, 'deadline_seconds' => 3600],
];
