<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $from_narration_id
 * @property int $to_narration_id
 * @property string $relation_type
 * @property string|null $evidence
 * @property int|null $scholar_id
 * @property int|null $citation_id
 * @property int|null $raw_record_id
 * @property string $review_state
 */
class NarrationRelation extends Model
{
    /** @var list<string> */
    protected $guarded = ['id'];

    /**
     * @return BelongsTo<HadithNarration, $this>
     */
    public function fromNarration(): BelongsTo
    {
        return $this->belongsTo(HadithNarration::class, 'from_narration_id');
    }

    /**
     * @return BelongsTo<HadithNarration, $this>
     */
    public function toNarration(): BelongsTo
    {
        return $this->belongsTo(HadithNarration::class, 'to_narration_id');
    }
}
