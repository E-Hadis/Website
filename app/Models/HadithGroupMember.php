<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $hadith_id
 * @property int $narration_id
 * @property string $relation_type
 * @property string|null $evidence
 * @property string $review_state
 * @property array<string, mixed>|null $provenance
 */
class HadithGroupMember extends Model
{
    /** @var list<string> */
    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'provenance' => 'array',
        ];
    }

    /**
     * @return BelongsTo<Hadith, $this>
     */
    public function hadith(): BelongsTo
    {
        return $this->belongsTo(Hadith::class, 'hadith_id');
    }

    /**
     * @return BelongsTo<HadithNarration, $this>
     */
    public function narration(): BelongsTo
    {
        return $this->belongsTo(HadithNarration::class, 'narration_id');
    }
}
