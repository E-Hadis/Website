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
 * @property string $original_title
 * @property string|null $work_type
 * @property int|null $primary_language_id
 * @property string $publication_state
 * @property int|null $raw_record_id
 */
class Work extends Model
{
    /** @var list<string> */
    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::creating(static function (self $work): void {
            if (empty($work->public_id)) {
                $work->public_id = (string) Str::uuid();
            }
        });
    }

    /**
     * @return BelongsTo<Locale, $this>
     */
    public function primaryLanguage(): BelongsTo
    {
        return $this->belongsTo(Locale::class, 'primary_language_id');
    }

    /**
     * @return HasMany<WorkTitle, $this>
     */
    public function titles(): HasMany
    {
        return $this->hasMany(WorkTitle::class, 'work_id');
    }

    /**
     * @return HasMany<WorkEdition, $this>
     */
    public function editions(): HasMany
    {
        return $this->hasMany(WorkEdition::class, 'work_id');
    }

    /**
     * @return HasMany<WorkAuthor, $this>
     */
    public function authors(): HasMany
    {
        return $this->hasMany(WorkAuthor::class, 'work_id');
    }

    /**
     * @return HasMany<Manuscript, $this>
     */
    public function manuscripts(): HasMany
    {
        return $this->hasMany(Manuscript::class, 'work_id');
    }

    /**
     * @return HasMany<WorkSection, $this>
     */
    public function sections(): HasMany
    {
        return $this->hasMany(WorkSection::class, 'work_id');
    }

    /**
     * @return HasMany<NumberingScheme, $this>
     */
    public function numberingSchemes(): HasMany
    {
        return $this->hasMany(NumberingScheme::class, 'work_id');
    }
}
