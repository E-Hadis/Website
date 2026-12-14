<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $from_topic_id
 * @property int $to_topic_id
 * @property string $type
 * @property ?int $citation_id
 */
class TopicRelation extends Model
{
    protected $fillable = [
        'from_topic_id',
        'to_topic_id',
        'type',
        'citation_id',
    ];
}
