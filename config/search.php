<?php

declare(strict_types=1);

return [
    'client' => 'typesense',

    'typesense' => [
        'host' => env('TYPESENSE_HOST', 'typesense'),
        'port' => (int) env('TYPESENSE_PORT', 8108),
        'protocol' => env('TYPESENSE_PROTOCOL', 'http'),
        'search_key' => env('TYPESENSE_SEARCH_KEY', ''),
        'write_key' => env('TYPESENSE_WRITE_KEY', ''),
        'timeout_seconds' => (int) env('TYPESENSE_TIMEOUT', 2),
    ],

    'collection_prefix' => env('SEARCH_COLLECTION_PREFIX', 'library_search'),
    'locales' => ['ar', 'tr', 'en'],
    'max_per_page' => 50,
];
