<?php

declare(strict_types=1);

return [
    'key_prefix' => env('READ_MODEL_KEY_PREFIX', 'eh'),
    'schema_version' => 'v1',

    'outbox' => [
        'active_sinks' => ['snapshot', 'redis'],
        'batch_chunk_size' => 500,
        'max_attempts' => 5,
        'retry_backoff_seconds' => [2, 10, 30, 120, 300],
        'poll_batch_size' => 50,
        'poll_sleep_ms' => 250,
    ],

    'ttl_seconds' => [
        'detail_min' => 7 * 86400,
        'detail_max' => 30 * 86400,
        'search_min' => 5 * 60,
        'search_max' => 15 * 60,
        'negative_cache_min' => 30,
        'negative_cache_max' => 60,
        'negative_cache' => 45,
    ],

    'single_flight' => [
        'lock_ttl_ms' => 10000,
        'lock_ttl_seconds' => 10,
        'wait_ms' => 1500,
    ],

    'circuit_breaker' => [
        'failure_threshold' => 5,
        'cooldown_seconds' => 15,
    ],

    'snapshot_inline_max_bytes' => (int) env('SNAPSHOT_INLINE_MAX_BYTES', 65536),
];
