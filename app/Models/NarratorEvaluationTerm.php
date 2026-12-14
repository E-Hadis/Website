<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $code
 * @property string $original_term
 * @property string $taxonomy
 * @property string $version
 */
class NarratorEvaluationTerm extends Model
{
    protected $fillable = [
        'code',
        'original_term',
        'taxonomy',
        'version',
    ];
}
