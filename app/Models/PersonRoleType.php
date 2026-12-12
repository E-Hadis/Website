<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $code
 * @property string $state
 */
class PersonRoleType extends Model
{
    public const UPDATED_AT = null;

    /** @var list<string> */
    protected $guarded = ['id'];

    /**
     * @return HasMany<PersonRoleTypeTranslation, $this>
     */
    public function translations(): HasMany
    {
        return $this->hasMany(PersonRoleTypeTranslation::class, 'role_type_id');
    }

    /**
     * @return HasMany<PersonRole, $this>
     */
    public function personRoles(): HasMany
    {
        return $this->hasMany(PersonRole::class, 'role_type_id');
    }
}
