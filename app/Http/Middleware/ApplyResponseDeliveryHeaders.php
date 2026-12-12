<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ApplyResponseDeliveryHeaders
{
    /**
     * Enforces Vary, X-Accel-Buffering, and private/no-store safety invariants before sending headers.
     *
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($response instanceof StreamedResponse && ! $response->headers->has('X-Accel-Buffering')) {
            $response->headers->set('X-Accel-Buffering', 'no');
        }

        $hasCookies = $response->headers->getCookies() !== [];
        $contentType = (string) $response->headers->get('Content-Type', '');
        if ($response->getStatusCode() >= 500 || $hasCookies || str_starts_with($contentType, 'text/event-stream')) {
            $response->headers->set('Cache-Control', 'private, no-store');
        }

        if (! $response->headers->has('Vary')) {
            $response->headers->set('Vary', 'Accept-Encoding');
        }

        return $response;
    }
}
