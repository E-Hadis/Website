<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\User;

final class AdminPolicy extends BasePolicy
{
    public function manage(User $user): bool
    {
        return $this->isVerifiedActive($user) && $this->isAdmin($user);
    }
}
