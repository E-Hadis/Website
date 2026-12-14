<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $public_id
 * @property int $surah_id
 * @property int $verse_number
 */
class QuranVerse extends Model
{
    protected $fillable = [
        'public_id',
        'surah_id',
        'verse_number',
    ];
}
