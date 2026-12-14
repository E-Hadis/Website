<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $topic_id
 * @property int $locale_id
 * @property string $name
 * @property ?string $description
 */
class TopicTranslation extends Model
{
    protected $fillable = [
        'topic_id',
        'locale_id',
        'name',
        'description',
    ];
}
