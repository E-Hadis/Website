<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $hadith_id
 * @property int $topic_id
 * @property string $review_state
 */
class HadithTopic extends Model
{
    public $incrementing = false;

    protected $primaryKey = 'hadith_id';

    protected $fillable = [
        'hadith_id',
        'topic_id',
        'review_state',
    ];
}
