<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $role_type_id
 * @property int $locale_id
 * @property string $label
 */
class PersonRoleTypeTranslation extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    /** @var list<string> */
    protected $guarded = [];

    /**
     * @return BelongsTo<PersonRoleType, $this>
     */
    public function roleType(): BelongsTo
    {
        return $this->belongsTo(PersonRoleType::class, 'role_type_id');
    }

    /**
     * @return BelongsTo<Locale, $this>
     */
    public function locale(): BelongsTo
    {
        return $this->belongsTo(Locale::class, 'locale_id');
    }
}
