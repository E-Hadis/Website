<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $locale_id
 * @property string $entity_type
 * @property int|null $surah_id
 * @property int|null $hadith_id
 * @property int|null $topic_id
 * @property int|null $person_id
 * @property int|null $work_id
 * @property int|null $commentary_id
 * @property string $slug
 * @property string $normalized_slug
 * @property bool $is_current
 * @property Carbon $created_at
 * @property Carbon|null $retired_at
 */
class LocalizedSlug extends Model
{
    public const CREATED_AT = 'created_at';

    public const UPDATED_AT = null;

    /** @var list<string> */
    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_current' => 'boolean',
            'created_at' => 'immutable_datetime',
            'retired_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<Locale, $this>
     */
    public function locale(): BelongsTo
    {
        return $this->belongsTo(Locale::class, 'locale_id');
    }

    public function targetEntityId(): int
    {
        return match ($this->entity_type) {
            'surah' => (int) $this->surah_id,
            'hadith' => (int) $this->hadith_id,
            'topic' => (int) $this->topic_id,
            'person' => (int) $this->person_id,
            'work' => (int) $this->work_id,
            'commentary' => (int) $this->commentary_id,
            default => 0,
        };
    }
}
