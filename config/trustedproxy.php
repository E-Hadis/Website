<?php

declare(strict_types=1);

$raw = (string) env('TRUSTED_PROXIES', '');
$list = array_values(array_filter(array_map('trim', explode(',', $raw)), static fn (string $v): bool => $v !== ''));

return [
    /*
    |--------------------------------------------------------------------------
    | Trusted Proxy CIDR Ranges (Cloudflare / K3s Ingress)
    |--------------------------------------------------------------------------
    | Only requests whose REMOTE_ADDR matches one of these CIDRs may supply
    | CF-Connecting-IP or X-Forwarded-For headers. Empty by default (deny spoof).
    */
    'proxies' => $list,
];
