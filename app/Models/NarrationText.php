<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $narration_id
 * @property int $text_id
 * @property string $role
 * @property int $ordinal
 * @property array<string, mixed>|null $source_offsets
 * @property string|null $offset_convention
 */
class NarrationText extends Model
{
    public const UPDATED_AT = null;

    /** @var list<string> */
    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'source_offsets' => 'array',
        ];
    }

    /**
     * @return BelongsTo<HadithNarration, $this>
     */
    public function narration(): BelongsTo
    {
        return $this->belongsTo(HadithNarration::class, 'narration_id');
    }

    /**
     * @return BelongsTo<HadithText, $this>
     */
    public function text(): BelongsTo
    {
        return $this->belongsTo(HadithText::class, 'text_id');
    }
}
