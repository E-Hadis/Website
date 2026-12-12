<?php

declare(strict_types=1);

return [
    'key_prefix' => env('READ_MODEL_KEY_PREFIX', 'eh'),
    'schema_version' => 'v1',

    'ttl_seconds' => [
        'detail_min' => 7 * 86400,
        'detail_max' => 30 * 86400,
        'search_min' => 5 * 60,
        'search_max' => 15 * 60,
        'negative_cache' => 45,
    ],

    'single_flight' => [
        'lock_ttl_seconds' => 10,
        'wait_ms' => 1500,
    ],

    'snapshot_inline_max_bytes' => (int) env('SNAPSHOT_INLINE_MAX_BYTES', 65536),
];
