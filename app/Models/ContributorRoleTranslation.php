<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $role_id
 * @property int $locale_id
 * @property string $label
 */
class ContributorRoleTranslation extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    /** @var list<string> */
    protected $guarded = [];

    /**
     * @return BelongsTo<ContributorRole, $this>
     */
    public function role(): BelongsTo
    {
        return $this->belongsTo(ContributorRole::class, 'role_id');
    }

    /**
     * @return BelongsTo<Locale, $this>
     */
    public function locale(): BelongsTo
    {
        return $this->belongsTo(Locale::class, 'locale_id');
    }
}
