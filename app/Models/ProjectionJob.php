<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $idempotency_key
 * @property string $entity_type
 * @property int $entity_id
 * @property string $locale
 * @property string $projection_kind
 * @property int $target_revision
 * @property string $state
 * @property int $retries
 * @property string|null $last_error
 * @property Carbon $available_at
 */
class ProjectionJob extends Model
{
    /** @var list<string> */
    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'available_at' => 'immutable_datetime',
        ];
    }
}
