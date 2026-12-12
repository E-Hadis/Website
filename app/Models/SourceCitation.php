<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int|null $work_id
 * @property int|null $edition_id
 * @property int|null $manuscript_id
 * @property int|null $section_id
 * @property string|null $volume
 * @property string|null $page
 * @property string|null $locator
 * @property string|null $url
 * @property string|null $quotation
 * @property int|null $raw_record_id
 */
class SourceCitation extends Model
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
     * @return BelongsTo<WorkEdition, $this>
     */
    public function edition(): BelongsTo
    {
        return $this->belongsTo(WorkEdition::class, 'edition_id');
    }

    /**
     * @return BelongsTo<Manuscript, $this>
     */
    public function manuscript(): BelongsTo
    {
        return $this->belongsTo(Manuscript::class, 'manuscript_id');
    }

    /**
     * @return BelongsTo<WorkSection, $this>
     */
    public function section(): BelongsTo
    {
        return $this->belongsTo(WorkSection::class, 'section_id');
    }

    /**
     * @return BelongsTo<RawRecord, $this>
     */
    public function rawRecord(): BelongsTo
    {
        return $this->belongsTo(RawRecord::class, 'raw_record_id');
    }
}
