<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $from_work_id
 * @property int $to_work_id
 * @property string $kind
 * @property int|null $citation_id
 * @property string $review_state
 */
class WorkRelation extends Model
{
    /** @var list<string> */
    protected $guarded = ['id'];

    /**
     * @return BelongsTo<Work, $this>
     */
    public function fromWork(): BelongsTo
    {
        return $this->belongsTo(Work::class, 'from_work_id');
    }

    /**
     * @return BelongsTo<Work, $this>
     */
    public function toWork(): BelongsTo
    {
        return $this->belongsTo(Work::class, 'to_work_id');
    }

    /**
     * @return BelongsTo<SourceCitation, $this>
     */
    public function citation(): BelongsTo
    {
        return $this->belongsTo(SourceCitation::class, 'citation_id');
    }
}
