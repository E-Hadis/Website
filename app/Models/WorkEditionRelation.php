<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $from_edition_id
 * @property int $to_edition_id
 * @property string $relation_type
 * @property int|null $citation_id
 * @property string $review_state
 */
class WorkEditionRelation extends Model
{
    /** @var list<string> */
    protected $guarded = ['id'];

    /**
     * @return BelongsTo<WorkEdition, $this>
     */
    public function fromEdition(): BelongsTo
    {
        return $this->belongsTo(WorkEdition::class, 'from_edition_id');
    }

    /**
     * @return BelongsTo<WorkEdition, $this>
     */
    public function toEdition(): BelongsTo
    {
        return $this->belongsTo(WorkEdition::class, 'to_edition_id');
    }

    /**
     * @return BelongsTo<SourceCitation, $this>
     */
    public function citation(): BelongsTo
    {
        return $this->belongsTo(SourceCitation::class, 'citation_id');
    }
}
