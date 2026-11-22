<?php

return [
    // F2.3-A defines persistence only. No transport can be enabled here.
    'allow_real' => false,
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
