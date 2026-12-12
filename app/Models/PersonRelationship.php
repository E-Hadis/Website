<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $from_person_id
 * @property int $to_person_id
 * @property string $relationship_type
 * @property string|null $evidence
 * @property string $origin
 * @property int|null $citation_id
 * @property string $review_state
 */
class PersonRelationship extends Model
{
    /** @var list<string> */
    protected $guarded = ['id'];

    /**
     * @return BelongsTo<Person, $this>
     */
    public function fromPerson(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'from_person_id');
    }

    /**
     * @return BelongsTo<Person, $this>
     */
    public function toPerson(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'to_person_id');
    }
}
