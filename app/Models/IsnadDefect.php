<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $chain_id
 * @property string $defect_type
 * @property ?int $scholar_id
 * @property ?int $citation_id
 * @property ?string $description
 */
class IsnadDefect extends Model
{
    protected $fillable = [
        'chain_id',
        'defect_type',
        'scholar_id',
        'citation_id',
        'description',
    ];
}
