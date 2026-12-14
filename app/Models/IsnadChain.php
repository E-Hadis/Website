<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $narration_id
 * @property string $source_chain_key
 * @property ?string $original_isnad
 * @property string $completeness
 * @property ?int $citation_id
 * @property ?int $raw_record_id
 */
class IsnadChain extends Model
{
    protected $fillable = [
        'narration_id',
        'source_chain_key',
        'original_isnad',
        'completeness',
        'citation_id',
        'raw_record_id',
    ];

    /**
     * @return HasMany<IsnadNode, $this>
     */
    public function nodes(): HasMany
    {
        return $this->hasMany(IsnadNode::class, 'chain_id');
    }

    /**
     * @return HasMany<IsnadEdge, $this>
     */
    public function edges(): HasMany
    {
        return $this->hasMany(IsnadEdge::class, 'chain_id');
    }
}
