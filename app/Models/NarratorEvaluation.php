<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $narrator_id
 * @property ?int $critic_id
 * @property int $term_id
 * @property ?string $original_statement
 * @property ?string $context
 * @property ?int $citation_id
 * @property int $raw_record_id
 * @property string $review_state
 */
class NarratorEvaluation extends Model
{
    protected $fillable = [
        'narrator_id',
        'critic_id',
        'term_id',
        'original_statement',
        'context',
        'citation_id',
        'raw_record_id',
        'review_state',
    ];

    /**
     * @return BelongsTo<NarratorEvaluationTerm, $this>
     */
    public function term(): BelongsTo
    {
        return $this->belongsTo(NarratorEvaluationTerm::class, 'term_id');
    }
}
