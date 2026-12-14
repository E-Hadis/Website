<?php

declare(strict_types=1);

namespace App\Services\Security;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

final class RouteRateLimiter
{
    public static function register(): void
    {
        RateLimiter::for('public-read', static function (Request $request): Limit {
            $max = max(1, (int) config('rate_limits.public_read_per_minute', 120));

            return self::buildLimit($request, 'public-read', $max);
        });

        RateLimiter::for('search', static function (Request $request): Limit {
            $max = max(1, (int) config('rate_limits.search_per_minute', 60));

            return self::buildLimit($request, 'search', $max);
        });

        RateLimiter::for('autocomplete', static function (Request $request): Limit {
            $max = max(1, (int) config('rate_limits.autocomplete_per_minute', 60));

            return self::buildLimit($request, 'autocomplete', $max);
        });
    }

    /**
     * Resolve client IP safely: ignore X-Forwarded-For / CF-Connecting-IP unless REMOTE_ADDR is inside trustedproxy CIDR.
     */
    public static function resolveClientIp(Request $request): string
    {
        $remoteAddr = (string) ($request->server('REMOTE_ADDR') ?? $request->ip() ?? '0.0.0.0');
        /** @var list<string> $trusted */
        $trusted = (array) config('trustedproxy.proxies', []);

        if ($trusted !== [] && IpUtils::checkIp($remoteAddr, $trusted)) {
            $cfIp = trim((string) $request->header('CF-Connecting-IP', ''));
            if ($cfIp !== '' && filter_var($cfIp, FILTER_VALIDATE_IP) !== false) {
                return $cfIp;
            }

            $xff = trim((string) $request->header('X-Forwarded-For', ''));
            if ($xff !== '') {
                $first = trim(explode(',', $xff)[0]);
                if (filter_var($first, FILTER_VALIDATE_IP) !== false) {
                    return $first;
                }
            }
        }

        return $remoteAddr;
    }

    private static function buildLimit(Request $request, string $bucket, int $perMinute): Limit
    {
        $ipHash = hash('sha256', self::resolveClientIp($request));

        return Limit::perMinute($perMinute)
            ->by("eh:rl:v1:{$bucket}:{$ipHash}")
            ->response(static function (Request $req, array $headers): Response {
                $retryAfter = (int) ($headers['Retry-After'] ?? 60);

                return response()->json([
                    'error' => 'too_many_requests',
                    'retry_after' => $retryAfter,
                ], 429, array_merge($headers, [
                    'Retry-After' => (string) max(1, $retryAfter),
                    'Cache-Control' => 'private, no-store',
                ]));
            });
    }
}
