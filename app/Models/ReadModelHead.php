<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $entity_type
 * @property int $entity_id
 * @property string $locale
 * @property string $projection_kind
 * @property int $published_revision
 * @property int $snapshot_id
 * @property string $status
 * @property Carbon $published_at
 * @property Carbon $updated_at
 */
class ReadModelHead extends Model
{
    public const CREATED_AT = null;

    public const UPDATED_AT = 'updated_at';

    /** @var list<string> */
    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'published_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<ReadModelSnapshot, $this>
     */
    public function snapshot(): BelongsTo
    {
        return $this->belongsTo(ReadModelSnapshot::class, 'snapshot_id');
    }
}
