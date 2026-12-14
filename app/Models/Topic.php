<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $public_id
 * @property ?int $parent_id
 * @property string $code
 * @property string $state
 */
class Topic extends Model
{
    protected $fillable = [
        'public_id',
        'parent_id',
        'code',
        'state',
    ];

    /**
     * @return BelongsTo<Topic, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /**
     * @return HasMany<TopicTranslation, $this>
     */
    public function translations(): HasMany
    {
        return $this->hasMany(TopicTranslation::class);
    }
}
