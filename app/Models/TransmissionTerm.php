<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $code
 * @property string $original_ar
 * @property array<string, string> $localized_labels
 */
class TransmissionTerm extends Model
{
    protected $fillable = [
        'code',
        'original_ar',
        'localized_labels',
    ];

    protected function casts(): array
    {
        return [
            'localized_labels' => 'array',
        ];
    }
}
