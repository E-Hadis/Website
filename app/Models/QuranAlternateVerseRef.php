<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $numbering_scheme_id
 * @property int $surah_id
 * @property string $external_verse_number
 * @property ?int $citation_id
 */
class QuranAlternateVerseRef extends Model
{
    protected $fillable = [
        'numbering_scheme_id',
        'surah_id',
        'external_verse_number',
        'citation_id',
    ];
}
