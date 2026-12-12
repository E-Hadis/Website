<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;

class LoginController extends Controller
{
    public function __construct(
        private readonly AuditService $audit,
    ) {}

    public function store(Request $request, string $locale): JsonResponse
    {
        /** @var array{email: string, password: string, remember?: bool} $validated */
        $validated = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string'],
            'remember' => ['sometimes', 'boolean'],
        ]);

        /** @var User|null $user */
        $user = User::query()->where('email', strtolower(trim($validated['email'])))->first();

        if (! $user instanceof User || ! Hash::check($validated['password'], $user->password)) {
            return response()
                ->json(['message' => 'Invalid credentials.'], 422)
                ->header('Cache-Control', 'private, no-store');
        }

        if (! $user->isActive()) {
            return response()
                ->json(['message' => 'Account is not active.'], 403)
                ->header('Cache-Control', 'private, no-store');
        }

        Auth::login($user, (bool) ($validated['remember'] ?? false));
        $request->session()->regenerate();
        $request->session()->forget('mfa_verified_at');

        $this->audit->record(
            actorType: 'user',
            actorUserId: $user->id,
            action: 'auth.login',
            targetType: 'user',
            targetId: $user->id,
            metadata: ['locale' => $locale, 'remember' => (bool) ($validated['remember'] ?? false)],
            request: $request,
        );

        return response()
            ->json([
                'status' => 'authenticated',
                'locale' => $locale,
                'email_verified' => $user->hasVerifiedEmail(),
                'mfa_required' => $user->isAdmin(),
            ], 200)
            ->header('Cache-Control', 'private, no-store');
    }

    public function destroy(Request $request, string $locale): JsonResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()
            ->json([
                'status' => 'logged_out',
                'locale' => $locale,
            ], 200)
            ->header('Cache-Control', 'private, no-store');
    }
}
