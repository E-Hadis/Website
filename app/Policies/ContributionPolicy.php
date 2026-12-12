<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Role;
use App\Models\User;

final class ContributionPolicy extends BasePolicy
{
    public function submit(User $user, ?int $localeId = null): bool
    {
        if (! $this->isVerifiedActive($user)) {
            return false;
        }

        return $user->hasRole(Role::CONTRIBUTOR, $localeId !== null ? 'locale' : null, $localeId)
            || $this->isAdmin($user);
    }

    public function vote(User $user, ?int $localeId = null): bool
    {
        return $this->submit($user, $localeId);
    }
}
