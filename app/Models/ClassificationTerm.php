<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $axis
 * @property string $code
 * @property array<string, string> $localized_labels
 * @property ?string $source
 */
class ClassificationTerm extends Model
{
    protected $fillable = [
        'axis',
        'code',
        'localized_labels',
        'source',
    ];

    protected function casts(): array
    {
        return [
            'localized_labels' => 'array',
        ];
    }
}
