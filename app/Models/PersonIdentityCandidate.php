<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $person_a_id
 * @property int $person_b_id
 * @property string $confidence
 * @property array<string, mixed> $evidence
 * @property string $decision
 */
class PersonIdentityCandidate extends Model
{
    /** @var list<string> */
    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'evidence' => 'array',
        ];
    }

    /**
     * @return BelongsTo<Person, $this>
     */
    public function personA(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'person_a_id');
    }

    /**
     * @return BelongsTo<Person, $this>
     */
    public function personB(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'person_b_id');
    }
}
