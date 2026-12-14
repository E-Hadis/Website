<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $chain_id
 * @property int $position
 * @property int $occurrence
 * @property ?int $person_id
 * @property ?string $original_name
 * @property string $node_role
 * @property ?int $raw_record_id
 */
class IsnadNode extends Model
{
    protected $fillable = [
        'chain_id',
        'position',
        'occurrence',
        'person_id',
        'original_name',
        'node_role',
        'raw_record_id',
    ];
}
