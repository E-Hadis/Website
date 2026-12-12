<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Http\CacheHeaderPolicy;
use App\Services\Http\ResponseDelivery;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RejectZeroRttMutations
{
    public function __construct(
        private readonly ResponseDelivery $delivery,
    ) {}

    /**
     * Rejects QUIC 0-RTT Early-Data replay-sensitive mutation requests with 425 Too Early (§6.3.1).
     *
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (trim((string) $request->header('Early-Data', '')) === '1' && ! $request->isMethodSafe()) {
            return $this->delivery->noBody(425, CacheHeaderPolicy::privateNoStore(), [
                'Retry-After' => '1',
                'X-Zero-Rtt-Rejected' => '1',
            ]);
        }

        return $next($request);
    }
}
