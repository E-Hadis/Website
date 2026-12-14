<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $code
 * @property string $original_term
 * @property string $normalization_version
 * @property string $display_family
 */
class GradeTerm extends Model
{
    protected $fillable = [
        'code',
        'original_term',
        'normalization_version',
        'display_family',
    ];
}
