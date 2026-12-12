<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $edition_id
 * @property int $person_id
 * @property int $role_id
 * @property int|null $citation_id
 * @property int $credit_order
 * @property string|null $credited_name
 * @property string $review_state
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class TranslationEditionContributor extends Model
{
    public $incrementing = false;

    /** @var list<string> */
    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<TranslationEdition, $this>
     */
    public function edition(): BelongsTo
    {
        return $this->belongsTo(TranslationEdition::class, 'edition_id');
    }

    /**
     * @return BelongsTo<Person, $this>
     */
    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'person_id');
    }

    /**
     * @return BelongsTo<ContributorRole, $this>
     */
    public function role(): BelongsTo
    {
        return $this->belongsTo(ContributorRole::class, 'role_id');
    }
}
