<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $public_id
 * @property int|null $citation_id
 * @property string $source_entry_key
 * @property int|null $attributed_person_id
 * @property int|null $attribution_type_id
 * @property string|null $full_original_text
 * @property int $raw_record_id
 * @property string $state
 */
class HadithNarration extends Model
{
    /** @var list<string> */
    protected $guarded = ['id'];

    /**
     * @return BelongsTo<Person, $this>
     */
    public function attributedPerson(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'attributed_person_id');
    }

    /**
     * @return HasMany<NarrationText, $this>
     */
    public function narrationTexts(): HasMany
    {
        return $this->hasMany(NarrationText::class, 'narration_id');
    }

    /**
     * @return HasMany<HadithReference, $this>
     */
    public function references(): HasMany
    {
        return $this->hasMany(HadithReference::class, 'narration_id');
    }
}
