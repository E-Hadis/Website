<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $narration_id
 * @property int $numbering_scheme_id
 * @property string $reference_text
 * @property string|null $volume
 * @property string|null $page
 * @property string|null $bab
 */
class HadithReference extends Model
{
    public const UPDATED_AT = null;

    /** @var list<string> */
    protected $guarded = ['id'];

    /**
     * @return BelongsTo<HadithNarration, $this>
     */
    public function narration(): BelongsTo
    {
        return $this->belongsTo(HadithNarration::class, 'narration_id');
    }

    /**
     * @return BelongsTo<NumberingScheme, $this>
     */
    public function numberingScheme(): BelongsTo
    {
        return $this->belongsTo(NumberingScheme::class, 'numbering_scheme_id');
    }
}
