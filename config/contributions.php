<?php

declare(strict_types=1);

return [
    'min_human_votes' => (int) env('CONTRIBUTION_MIN_HUMAN_VOTES', 20),
    'max_compare_sources' => (int) env('CONTRIBUTION_MAX_COMPARE_SOURCES', 8),
    'ai' => [
        'vendor' => (string) env('TRANSLATION_AI_VENDOR', 'gemini'),
        'model' => (string) env('TRANSLATION_AI_MODEL', 'gemini-2.5-flash'),
        'endpoint' => (string) env('TRANSLATION_AI_ENDPOINT', ''),
        'api_key' => (string) env('TRANSLATION_AI_API_KEY', ''),
        'timeout_seconds' => (int) env('TRANSLATION_AI_TIMEOUT', 15),
        'max_cost_micros_per_job' => (int) env('TRANSLATION_AI_MAX_COST_MICROS', 50000),
    ],
];
