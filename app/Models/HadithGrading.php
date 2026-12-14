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
 * @property ?int $scholar_id
 * @property int $grade_term_id
 * @property ?string $original_statement
 * @property ?string $reasoning
 * @property ?int $citation_id
 * @property ?int $raw_record_id
 * @property string $review_state
 */
class HadithGrading extends Model
{
    protected $fillable = [
        'hadith_id',
        'narration_id',
        'hadith_text_id',
        'chain_id',
        'scholar_id',
        'grade_term_id',
        'original_statement',
        'reasoning',
        'citation_id',
        'raw_record_id',
        'review_state',
    ];

    /**
     * @return BelongsTo<GradeTerm, $this>
     */
    public function gradeTerm(): BelongsTo
    {
        return $this->belongsTo(GradeTerm::class);
    }
}
