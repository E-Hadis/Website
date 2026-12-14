<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $verse_id
 * @property int $version_id
 * @property string $exact_text
 * @property string $normalized_search_text
 * @property string $checksum
 */
class QuranVerseText extends Model
{
    protected $fillable = [
        'verse_id',
        'version_id',
        'exact_text',
        'normalized_search_text',
        'checksum',
    ];
}
