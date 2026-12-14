<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $from_hadith_id
 * @property int $to_hadith_id
 * @property string $relation_type
 * @property string|null $evidence
 * @property int|null $scholar_id
 * @property int|null $citation_id
 * @property int|null $raw_record_id
 * @property string $review_state
 */
class HadithRelation extends Model
{
    /** @var list<string> */
    protected $guarded = ['id'];

    /**
     * @return BelongsTo<Hadith, $this>
     */
    public function fromHadith(): BelongsTo
    {
        return $this->belongsTo(Hadith::class, 'from_hadith_id');
    }

    /**
     * @return BelongsTo<Hadith, $this>
     */
    public function toHadith(): BelongsTo
    {
        return $this->belongsTo(Hadith::class, 'to_hadith_id');
    }
}
