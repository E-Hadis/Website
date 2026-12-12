<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $person_id
 * @property int|null $locale_id
 * @property string $name
 * @property string $normalized_name
 * @property string $name_type
 * @property int|null $citation_id
 * @property int|null $raw_record_id
 */
class PersonName extends Model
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
     * @return BelongsTo<Locale, $this>
     */
    public function locale(): BelongsTo
    {
        return $this->belongsTo(Locale::class, 'locale_id');
    }

    /**
     * @return BelongsTo<RawRecord, $this>
     */
    public function rawRecord(): BelongsTo
    {
        return $this->belongsTo(RawRecord::class, 'raw_record_id');
    }
}
