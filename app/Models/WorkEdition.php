<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property string $public_id
 * @property int $work_id
 * @property int|null $locale_id
 * @property string|null $publisher
 * @property int|null $publication_year
 * @property string|null $edition_label
 * @property int|null $license_id
 * @property array<string, mixed> $identifiers
 * @property string $state
 */
class WorkEdition extends Model
{
    /** @var list<string> */
    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::creating(static function (self $edition): void {
            if (empty($edition->public_id)) {
                $edition->public_id = (string) Str::uuid();
            }
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'identifiers' => 'array',
        ];
    }

    /**
     * @return BelongsTo<Work, $this>
     */
    public function work(): BelongsTo
    {
        return $this->belongsTo(Work::class, 'work_id');
    }

    /**
     * @return BelongsTo<Locale, $this>
     */
    public function locale(): BelongsTo
    {
        return $this->belongsTo(Locale::class, 'locale_id');
    }

    /**
     * @return BelongsTo<License, $this>
     */
    public function license(): BelongsTo
    {
        return $this->belongsTo(License::class, 'license_id');
    }

    /**
     * @return HasMany<EditionContributor, $this>
     */
    public function contributors(): HasMany
    {
        return $this->hasMany(EditionContributor::class, 'edition_id');
    }
}
