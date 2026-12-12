<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $code
 * @property string|null $description
 */
class Role extends Model
{
    public const UPDATED_AT = null;

    public const READER = 'reader';

    public const CONTRIBUTOR = 'contributor';

    public const LANGUAGE_REVIEWER = 'language_reviewer';

    public const SCHOLAR_REVIEWER = 'scholar_reviewer';

    public const MODERATOR = 'moderator';

    public const ADMIN = 'admin';

    /** @var list<string> */
    protected $guarded = ['id'];

    /**
     * @return HasMany<UserRole, $this>
     */
    public function userRoles(): HasMany
    {
        return $this->hasMany(UserRole::class, 'role_id');
    }
}
