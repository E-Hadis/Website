<?php

declare(strict_types=1);

return [
    'public_read_per_minute' => (int) env('RATE_LIMIT_PUBLIC_READ', 120),
    'search_per_minute' => (int) env('RATE_LIMIT_SEARCH', 60),
    'autocomplete_per_minute' => (int) env('RATE_LIMIT_AUTOCOMPLETE', 60),
];
