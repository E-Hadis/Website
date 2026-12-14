<?php

declare(strict_types=1);

namespace App\Providers;

use App\Models\User;
use App\Policies\AdminPolicy;
use App\Policies\ContributionPolicy;
use App\Policies\EditorialPolicy;
use App\Services\ReadModel\DatabaseSnapshotRecovery;
use App\Services\ReadModel\SnapshotRecoveryInterface;
use App\Services\Security\RouteRateLimiter;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(SnapshotRecoveryInterface::class, DatabaseSnapshotRecovery::class);
    }

    public function boot(): void
    {
        RouteRateLimiter::register();

        RateLimiter::for('login', static function (Request $request): Limit {
            $email = strtolower(trim((string) $request->input('email', '')));

            return Limit::perMinute(10)->by($email.'|'.$request->ip());
        });

        Gate::define('contribution.submit', static fn (User $user, ?int $localeId = null): bool => (new ContributionPolicy)->submit($user, $localeId));
        Gate::define('contribution.vote', static fn (User $user, ?int $localeId = null): bool => (new ContributionPolicy)->vote($user, $localeId));
        Gate::define('editorial.reviewLanguage', static fn (User $user, ?int $localeId = null): bool => (new EditorialPolicy)->reviewLanguage($user, $localeId));
        Gate::define('editorial.reviewScholar', static fn (User $user, ?int $workId = null): bool => (new EditorialPolicy)->reviewScholar($user, $workId));
        Gate::define('editorial.moderate', static fn (User $user): bool => (new EditorialPolicy)->moderate($user));
        Gate::define('admin.manage', static fn (User $user): bool => (new AdminPolicy)->manage($user));
    }
}
