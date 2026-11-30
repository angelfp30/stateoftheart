<?php

use App\Services\FileSearch\OperationalPolicy;

return [
    // Only the protected per-command CLI scope may opt in; never config:cache or .env.
    'allow_real' => false,
    // Permission rehearsal only. No environment variable and no live issuer.
    'simulate_trial' => false,
    // Explicit in-memory opt-in for C3 tests; never read from the environment.
    'simulate_store_creation' => false,
    // C4 opt-in is testing-only and never inherited by the closed C3 flow.
    'simulate_document_preparation' => false,
    // C6 is a separate testing-only opt-in; never read from the environment.
    'simulate_inventory_verification' => false,
    // D is manual and testing-only; never enabled through the environment.
    'simulate_cleanup' => false,
    'api_key' => '', // Credentials are delivered only to supervised CLI units, never cached.
    // Set explicitly for a future authorized deployment; never infer from an API key.
    'provider_project_key' => null,
    // Zero capacity and an unset interval authorize no remote preparation.
    'operational_policy' => OperationalPolicy::defaults(),
    'profile' => [
        'version' => 1,
        'api_version' => 'v1beta',
        'embedding_model' => 'models/gemini-embedding-2',
        // Omit chunkingConfig in the future request; no numerical defaults are assumed.
        'chunking' => 'provider_default',
        // Application transport limits, not Google quota or billing guarantees.
        'limits' => [
            'connect_timeout_seconds' => 10,
            'request_timeout_seconds' => 45,
            'max_response_bytes' => 2097152,
        ],
    ],
];
