<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $code
 * @property string $scope_policy
 * @property string $state
 */
class ContributorRole extends Model
{
    public const UPDATED_AT = null;

    /** @var list<string> */
    protected $guarded = ['id'];

    /**
     * @return HasMany<ContributorRoleTranslation, $this>
     */
    public function translations(): HasMany
    {
        return $this->hasMany(ContributorRoleTranslation::class, 'role_id');
    }
}
