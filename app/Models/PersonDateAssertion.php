<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $person_id
 * @property string $event
 * @property string $calendar
 * @property int|null $year_from
 * @property int|null $year_to
 * @property int|null $month_val
 * @property int|null $day_val
 * @property string|null $raw_text
 * @property string $precision
 * @property int|null $citation_id
 * @property int|null $raw_record_id
 */
class PersonDateAssertion extends Model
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
}
