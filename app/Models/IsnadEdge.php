<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $chain_id
 * @property int $from_node_id
 * @property int $to_node_id
 * @property ?int $transmission_term_id
 * @property ?string $original_phrase
 * @property ?string $evidence
 */
class IsnadEdge extends Model
{
    protected $fillable = [
        'chain_id',
        'from_node_id',
        'to_node_id',
        'transmission_term_id',
        'original_phrase',
        'evidence',
    ];
}
