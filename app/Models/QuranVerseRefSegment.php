<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $alternate_ref_id
 * @property int $verse_text_id
 * @property int $ordinal
 * @property ?int $start_offset
 * @property ?int $end_offset
 * @property ?string $offset_convention
 */
class QuranVerseRefSegment extends Model
{
    protected $fillable = [
        'alternate_ref_id',
        'verse_text_id',
        'ordinal',
        'start_offset',
        'end_offset',
        'offset_convention',
    ];
}
