<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property ?int $hadith_id
 * @property ?int $narration_id
 * @property ?int $hadith_text_id
 * @property int $term_id
 * @property ?int $citation_id
 * @property ?int $scholar_id
 * @property ?int $raw_record_id
 * @property string $review_state
 */
class HadithClassification extends Model
{
    protected $fillable = [
        'hadith_id',
        'narration_id',
        'hadith_text_id',
        'term_id',
        'citation_id',
        'scholar_id',
        'raw_record_id',
        'review_state',
    ];

    /**
     * @return BelongsTo<ClassificationTerm, $this>
     */
    public function term(): BelongsTo
    {
        return $this->belongsTo(ClassificationTerm::class, 'term_id');
    }
}
