<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property ?int $hadith_id
 * @property int $topic_id
 * @property string $origin
 * @property ?int $author_id
 * @property ?int $citation_id
 * @property ?int $raw_record_id
 * @property ?string $explanation
 * @property string $review_state
 */
class TopicAssignmentEvidence extends Model
{
    protected $table = 'topic_assignment_evidence';

    protected $fillable = [
        'hadith_id',
        'topic_id',
        'origin',
        'author_id',
        'citation_id',
        'raw_record_id',
        'explanation',
        'review_state',
    ];
}
