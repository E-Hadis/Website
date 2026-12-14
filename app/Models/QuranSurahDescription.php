<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $surah_id
 * @property int $locale_id
 * @property ?string $short_text
 * @property ?string $long_text
 * @property int $citation_id
 * @property ?int $author_id
 * @property int $revision
 * @property string $review_state
 */
class QuranSurahDescription extends Model
{
    protected $fillable = [
        'surah_id',
        'locale_id',
        'short_text',
        'long_text',
        'citation_id',
        'author_id',
        'revision',
        'review_state',
    ];
}
