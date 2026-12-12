<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RequireAdminMfa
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

        if (! $user->isAdmin() || ! $user->hasConfirmedMfa()) {
            return response()->json(['message' => 'Admin role with confirmed MFA is required.'], 403)
                ->header('Cache-Control', 'private, no-store');
        }

        if (! $request->hasSession() || empty($request->session()->get('mfa_verified_at'))) {
            return response()->json(['message' => 'MFA verification required for this session.'], 403)
                ->header('Cache-Control', 'private, no-store');
        }

        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
