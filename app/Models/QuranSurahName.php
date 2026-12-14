<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $surah_id
 * @property int $locale_id
 * @property string $name
 * @property string $name_kind
 * @property ?int $citation_id
 */
class QuranSurahName extends Model
{
    protected $fillable = [
        'surah_id',
        'locale_id',
        'name',
        'name_kind',
        'citation_id',
    ];
}
