<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\User;

abstract class BasePolicy
{
    protected function isVerifiedActive(User $user): bool
    {
        return $user->isActive() && $user->hasVerifiedEmail();
    }

    protected function isAdmin(User $user): bool
    {
        return $user->isAdmin();
    }
}
