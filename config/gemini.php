<?php

return [
    'api_key' => '', // Credentials are delivered only to supervised CLI units, never cached.
    'allow_real' => false, // General probes and web transport remain closed.
    'model' => 'gemini-4-hydrogen',
    'candidates' => ['gemini-4-hydrogen', 'gemini-3.8-flash'],
    'embedding_model' => 'models/gemini-embedding-2',
    'root' => storage_path('app/private/gemini-probes'),
    'timeout_seconds' => 45,
    'poll_attempts' => 20,
    'poll_delay_ms' => 3000,
    'interaction_poll_attempts' => 15,
    'interaction_poll_delay_ms' => 5000,
    'interaction_window_seconds' => 180,
    'interaction_poll_timeout_seconds' => 15,
    'max_requests' => 200,
    'max_generations' => 14,
    'max_output_tokens' => 2048,
    'budget_usd' => 3.0,
    // Reservations are safeguards, not a guaranteed provider billing cap.
    'generation_reserve_usd' => 0.20,
    'index_reserve_usd' => 0.02,
    // References checked 2026-11-17; review again before authorizing real calls.
    'pricing_valid_through' => '2026-12-31',
    'prices' => [
        'gemini-4-hydrogen' => ['input' => 1.50, 'output' => 7.50],
        'gemini-3.8-flash' => ['input' => 0.75, 'output' => 3.75],
    ],
];
