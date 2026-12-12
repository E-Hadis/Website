<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $person_id
 * @property int $role_type_id
 * @property int|null $citation_id
 * @property int|null $raw_record_id
 * @property string $review_state
 */
class PersonRole extends Model
{
    /** @var list<string> */
    protected $guarded = ['id'];

    /**
     * @return BelongsTo<Person, $this>
     */
    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'person_id');
    }

    /**
     * @return BelongsTo<PersonRoleType, $this>
     */
    public function roleType(): BelongsTo
    {
        return $this->belongsTo(PersonRoleType::class, 'role_type_id');
    }

    /**
     * @return BelongsTo<RawRecord, $this>
     */
    public function rawRecord(): BelongsTo
    {
        return $this->belongsTo(RawRecord::class, 'raw_record_id');
    }
}
