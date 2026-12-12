<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property string $public_id
 * @property string $name
 * @property string $email
 * @property Carbon|null $email_verified_at
 * @property string $password
 * @property int|null $preferred_locale_id
 * @property string $status
 */
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /** @var list<string> */
    protected $fillable = [
        'public_id',
        'name',
        'email',
        'email_verified_at',
        'password',
        'preferred_locale_id',
        'status',
    ];

    protected static function booted(): void
    {
        static::creating(static function (self $user): void {
            if (empty($user->public_id)) {
                $user->public_id = (string) Str::uuid();
            }
            if (empty($user->status)) {
                $user->status = 'active';
            }
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'immutable_datetime',
            'password' => 'hashed',
        ];
    }

    /**
     * @return BelongsTo<Locale, $this>
     */
    public function preferredLocale(): BelongsTo
    {
        return $this->belongsTo(Locale::class, 'preferred_locale_id');
    }

    /**
     * @return HasMany<UserRole, $this>
     */
    public function userRoles(): HasMany
    {
        return $this->hasMany(UserRole::class, 'user_id');
    }

    /**
     * @return HasOne<AdminMfaSecret, $this>
     */
    public function adminMfaSecret(): HasOne
    {
        return $this->hasOne(AdminMfaSecret::class, 'user_id');
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    public function hasRole(string $code, ?string $scopeType = null, ?int $scopeId = null): bool
    {
        if (! $this->isActive()) {
            return false;
        }

        return $this->userRoles()
            ->active()
            ->whereHas('role', static fn (Builder $query) => $query->where('code', $code))
            ->where(static function (Builder $query) use ($scopeType, $scopeId): void {
                if ($scopeType === null) {
                    $query->whereNull('scope_type');

                    return;
                }

                $query->whereNull('scope_type')
                    ->orWhere(static function (Builder $scoped) use ($scopeType, $scopeId): void {
                        $scoped->where('scope_type', $scopeType)
                            ->where('scope_id', $scopeId);
                    });
            })
            ->exists();
    }

    public function isAdmin(): bool
    {
        return $this->hasRole(Role::ADMIN);
    }

    public function hasConfirmedMfa(): bool
    {
        return $this->adminMfaSecret()
            ->whereNotNull('confirmed_at')
            ->exists();
    }
}
