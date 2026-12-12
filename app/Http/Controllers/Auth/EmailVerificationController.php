<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AuditService;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class EmailVerificationController extends Controller
{
    public function __construct(
        private readonly AuditService $audit,
    ) {}

    public function verify(Request $request, string $locale, int $id, string $hash): JsonResponse
    {
        /** @var User|null $actor */
        $actor = $request->user();

        if (! $actor instanceof User) {
            return response()->json(['message' => 'Authentication required.'], 401)
                ->header('Cache-Control', 'private, no-store');
        }

        if ($actor->id !== $id) {
            return response()->json(['message' => 'Forbidden.'], 403)
                ->header('Cache-Control', 'private, no-store');
        }

        if (! hash_equals(sha1($actor->getEmailForVerification()), $hash)) {
            return response()->json(['message' => 'Invalid verification hash.'], 403)
                ->header('Cache-Control', 'private, no-store');
        }

        if (! $actor->hasVerifiedEmail()) {
            $actor->markEmailAsVerified();
            event(new Verified($actor));
            $this->audit->record(
                actorType: 'user',
                actorUserId: $actor->id,
                action: 'auth.email_verified',
                targetType: 'user',
                targetId: $actor->id,
                metadata: ['locale' => $locale],
                request: $request,
            );
        }

        return response()
            ->json([
                'status' => 'verified',
                'locale' => $locale,
            ], 200)
            ->header('Cache-Control', 'private, no-store');
    }
}
