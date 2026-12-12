<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * @property int $id
 * @property string $event_uuid
 * @property string $actor_type
 * @property int|null $actor_user_id
 * @property string $action
 * @property string $target_type
 * @property int|null $target_id
 * @property string|null $source_ip_hash
 * @property string|null $request_id
 * @property string|null $reason
 * @property array<string, mixed> $metadata_json
 * @property Carbon $occurred_at
 */
class AuditEvent extends Model
{
    public const CREATED_AT = 'occurred_at';

    public const UPDATED_AT = null;

    /** @var list<string> */
    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::updating(static function (): void {
            throw new LogicException('AuditEvent records are immutable and cannot be updated.');
        });

        static::deleting(static function (): void {
            throw new LogicException('AuditEvent records are immutable and cannot be deleted.');
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'metadata_json' => 'array',
            'occurred_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }
}
