<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $work_id
 * @property int|null $edition_id
 * @property string $code
 * @property string $name
 * @property string|null $version
 */
class NumberingScheme extends Model
{
    public const UPDATED_AT = null;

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
}
