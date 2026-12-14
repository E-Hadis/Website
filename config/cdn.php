<?php

declare(strict_types=1);

return [
    'driver' => env('CDN_PURGE_DRIVER', 'log'),
    'base_url' => rtrim((string) env('APP_URL', 'https://e-hadis.net'), '/'),
    'cloudflare' => [
        'zone_id' => env('CLOUDFLARE_ZONE_ID'),
        'api_token' => env('CLOUDFLARE_API_TOKEN'),
        'supports_cache_tags' => (bool) env('CLOUDFLARE_SUPPORTS_CACHE_TAGS', false),
        'timeout_seconds' => (int) env('CLOUDFLARE_TIMEOUT_SECONDS', 5),
    ],
];
