<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $topic_id
 * @property int $locale_id
 * @property string $alias
 * @property string $normalized_alias
 */
class TopicAlias extends Model
{
    protected $fillable = [
        'topic_id',
        'locale_id',
        'alias',
        'normalized_alias',
    ];
}
