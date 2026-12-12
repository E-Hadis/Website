<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $work_id
 * @property int|null $locale_id
 * @property string $title
 * @property string $title_type
 * @property int|null $citation_id
 */
class WorkTitle extends Model
{
    /** @var list<string> */
    protected $guarded = ['id'];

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
     * @return BelongsTo<SourceCitation, $this>
     */
    public function citation(): BelongsTo
    {
        return $this->belongsTo(SourceCitation::class, 'citation_id');
    }
}
