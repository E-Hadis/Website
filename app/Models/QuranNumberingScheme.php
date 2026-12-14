<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $code
 * @property string $label
 * @property ?int $citation_id
 */
class QuranNumberingScheme extends Model
{
    protected $fillable = [
        'code',
        'label',
        'citation_id',
    ];
}
