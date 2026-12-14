<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $source_version_id
 * @property int $numbering_scheme_id
 * @property string $script
 * @property string $riwaya
 * @property string $checksum
 * @property string $review_state
 */
class QuranTextVersion extends Model
{
    protected $fillable = [
        'source_version_id',
        'numbering_scheme_id',
        'script',
        'riwaya',
        'checksum',
        'review_state',
    ];
}
