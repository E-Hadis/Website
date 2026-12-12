<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $outbox_event_id
 * @property string $sink_name
 * @property string $state
 * @property int $attempts
 * @property string|null $last_error
 * @property Carbon|null $next_retry_at
 * @property int|null $acked_revision
 * @property Carbon|null $acked_at
 * @property Carbon $updated_at
 */
class OutboxSinkState extends Model
{
    public const CREATED_AT = null;

    /** @var list<string> */
    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'next_retry_at' => 'immutable_datetime',
            'acked_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<OutboxEvent, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(OutboxEvent::class, 'outbox_event_id');
    }
}
