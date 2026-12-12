<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $public_id
 * @property int $locale_id
 * @property int|null $work_edition_id
 * @property string $code
 * @property string $kind
 * @property string $title
 * @property int $license_id
 * @property int|null $source_citation_id
 * @property string $state
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class TranslationEdition extends Model
{
    /** @var list<string> */
    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<Locale, $this>
     */
    public function locale(): BelongsTo
    {
        return $this->belongsTo(Locale::class, 'locale_id');
    }

    /**
     * @return BelongsTo<WorkEdition, $this>
     */
    public function workEdition(): BelongsTo
    {
        return $this->belongsTo(WorkEdition::class, 'work_edition_id');
    }

    /**
     * @return BelongsTo<License, $this>
     */
    public function license(): BelongsTo
    {
        return $this->belongsTo(License::class, 'license_id');
    }

    /**
     * @return BelongsTo<SourceCitation, $this>
     */
    public function sourceCitation(): BelongsTo
    {
        return $this->belongsTo(SourceCitation::class, 'source_citation_id');
    }

    /**
     * @return HasMany<TranslationEditionContributor, $this>
     */
    public function contributors(): HasMany
    {
        return $this->hasMany(TranslationEditionContributor::class, 'edition_id');
    }
}
