<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RequireVerifiedEmail
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json(['message' => 'Authentication required.'], 401)
                ->header('Cache-Control', 'private, no-store');
        }

        if (! $user->isActive() || ! $user->hasVerifiedEmail()) {
            return response()->json(['message' => 'Verified active email account required.'], 403)
                ->header('Cache-Control', 'private, no-store');
        }

        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
