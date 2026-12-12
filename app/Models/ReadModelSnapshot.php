<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $entity_type
 * @property int $entity_id
 * @property string $locale
 * @property string $projection_kind
 * @property int $revision
 * @property int $format_version
 * @property string $body_or_uri
 * @property string $etag
 * @property string $content_digest
 * @property int $byte_length
 * @property bool $is_withdrawn
 * @property Carbon $created_at
 */
class ReadModelSnapshot extends Model
{
    public const CREATED_AT = 'created_at';

    public const UPDATED_AT = null;

    /** @var list<string> */
    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_withdrawn' => 'boolean',
            'created_at' => 'immutable_datetime',
        ];
    }
}
