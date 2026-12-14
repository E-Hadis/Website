<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $public_id
 * @property int $number
 * @property int $canonical_verse_count
 * @property ?string $revelation_type
 * @property ?array<string, mixed> $metadata
 */
class QuranSurah extends Model
{
    protected $fillable = [
        'public_id',
        'number',
        'canonical_verse_count',
        'revelation_type',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
        ];
    }

    /**
     * @return HasMany<QuranVerse, $this>
     */
    public function verses(): HasMany
    {
        return $this->hasMany(QuranVerse::class, 'surah_id');
    }

    /**
     * @return HasMany<QuranSurahName, $this>
     */
    public function names(): HasMany
    {
        return $this->hasMany(QuranSurahName::class, 'surah_id');
    }
}
