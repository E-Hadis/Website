<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Role;
use App\Models\User;

final class EditorialPolicy extends BasePolicy
{
    public function reviewLanguage(User $user, ?int $localeId = null): bool
    {
        if (! $this->isVerifiedActive($user)) {
            return false;
        }

        return $user->hasRole(Role::LANGUAGE_REVIEWER, $localeId !== null ? 'locale' : null, $localeId)
            || $this->isAdmin($user);
    }

    public function reviewScholar(User $user, ?int $workId = null): bool
    {
        if (! $this->isVerifiedActive($user)) {
            return false;
        }

        return $user->hasRole(Role::SCHOLAR_REVIEWER, $workId !== null ? 'work' : null, $workId)
            || $this->isAdmin($user);
    }

    public function moderate(User $user): bool
    {
        if (! $this->isVerifiedActive($user)) {
            return false;
        }

        return $user->hasRole(Role::MODERATOR) || $this->isAdmin($user);
    }
}
