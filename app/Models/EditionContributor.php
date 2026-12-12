<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $edition_id
 * @property int $person_id
 * @property int $role_id
 * @property int|null $citation_id
 * @property int $credit_order
 * @property string|null $credited_name
 * @property string $review_state
 */
class EditionContributor extends Model
{
    /** @var list<string> */
    protected $guarded = ['id'];

    /**
     * @return BelongsTo<WorkEdition, $this>
     */
    public function edition(): BelongsTo
    {
        return $this->belongsTo(WorkEdition::class, 'edition_id');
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

    /**
     * @return BelongsTo<SourceCitation, $this>
     */
    public function citation(): BelongsTo
    {
        return $this->belongsTo(SourceCitation::class, 'citation_id');
    }
}
