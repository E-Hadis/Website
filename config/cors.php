<?php

declare(strict_types=1);

return [
    'paths' => ['*/giris', '*/cikis', '*/eposta-dogrula/*', '*/yonetim/*'],

    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],

    'allowed_origins' => array_values(array_filter([
        rtrim((string) env('APP_URL', 'http://localhost:8000'), '/'),
    ])),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['Content-Type', 'X-Requested-With', 'X-CSRF-TOKEN', 'Accept'],

    'exposed_headers' => ['ETag'],

    'max_age' => 0,

    'supports_credentials' => true,
];
