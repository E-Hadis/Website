<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $event_type
 * @property string $aggregate_type
 * @property int $aggregate_id
 * @property int $aggregate_revision
 * @property array<string, mixed> $payload
 * @property Carbon $occurred_at
 * @property Carbon|null $processed_at
 * @property int $attempts
 */
class OutboxEvent extends Model
{
    public const CREATED_AT = 'occurred_at';

    public const UPDATED_AT = null;

    /** @var list<string> */
    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'occurred_at' => 'immutable_datetime',
            'processed_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return HasMany<OutboxSinkState, $this>
     */
    public function sinkStates(): HasMany
    {
        return $this->hasMany(OutboxSinkState::class, 'outbox_event_id');
    }
}
