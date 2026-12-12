<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\AdminMfaSecret;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Auth\TotpService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class AdminMfaController extends Controller
{
    public function __construct(
        private readonly TotpService $totp,
        private readonly AuditService $audit,
    ) {}

    public function enroll(Request $request, string $locale): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json(['message' => 'Authentication required.'], 401)
                ->header('Cache-Control', 'private, no-store');
        }

        if (! $user->isAdmin() || ! $user->hasVerifiedEmail()) {
            return response()->json(['message' => 'Verified admin role required.'], 403)
                ->header('Cache-Control', 'private, no-store');
        }

        $secret = $this->totp->generateSecret();
        $plainRecovery = [];
        $hashedRecovery = [];

        for ($i = 0; $i < 6; $i++) {
            $code = strtoupper(Str::random(10));
            $plainRecovery[] = $code;
            $hashedRecovery[] = Hash::make($code);
        }

        AdminMfaSecret::query()->updateOrCreate(
            ['user_id' => $user->id],
            [
                'totp_secret_encrypted' => $secret,
                'recovery_codes_hash' => $hashedRecovery,
                'confirmed_at' => null,
            ],
        );

        $this->audit->record(
            actorType: 'user',
            actorUserId: $user->id,
            action: 'auth.mfa.enrolled',
            targetType: 'user',
            targetId: $user->id,
            metadata: ['locale' => $locale],
            request: $request,
        );

        return response()
            ->json([
                'status' => 'pending_confirmation',
                'locale' => $locale,
                'provisioning_uri' => $this->totp->provisioningUri('e-hadis.net', $user->email, $secret),
                'recovery_codes' => $plainRecovery,
            ], 200)
            ->header('Cache-Control', 'private, no-store');
    }

    public function verify(Request $request, string $locale): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json(['message' => 'Authentication required.'], 401)
                ->header('Cache-Control', 'private, no-store');
        }

        if (! $user->isAdmin()) {
            return response()->json(['message' => 'Admin role required.'], 403)
                ->header('Cache-Control', 'private, no-store');
        }

        /** @var array{code: string} $validated */
        $validated = $request->validate([
            'code' => ['required', 'string', 'size:6'],
        ]);

        /** @var AdminMfaSecret|null $mfa */
        $mfa = $user->adminMfaSecret()->first();

        if (! $mfa instanceof AdminMfaSecret || ! $this->totp->verify($mfa->totp_secret_encrypted, $validated['code'])) {
            return response()->json(['message' => 'Invalid TOTP code.'], 403)
                ->header('Cache-Control', 'private, no-store');
        }

        $now = now();
        $mfa->forceFill([
            'confirmed_at' => $mfa->confirmed_at ?? $now,
            'last_used_at' => $now,
        ])->save();

        $request->session()->put('mfa_verified_at', $now->toIso8601String());

        $this->audit->record(
            actorType: 'user',
            actorUserId: $user->id,
            action: 'auth.mfa.verified',
            targetType: 'user',
            targetId: $user->id,
            metadata: ['locale' => $locale],
            request: $request,
        );

        return response()
            ->json([
                'status' => 'mfa_verified',
                'locale' => $locale,
            ], 200)
            ->header('Cache-Control', 'private, no-store');
    }
}
