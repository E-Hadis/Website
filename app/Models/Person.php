<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property string $public_id
 * @property string|null $canonical_name_ar
 * @property string $display_name_fallback
 * @property bool $is_stub
 * @property string|null $birth_date_summary
 * @property string|null $death_date_summary
 * @property string $identity_state
 * @property int|null $raw_record_id
 */
class Person extends Model
{
    protected $table = 'persons';

    /** @var list<string> */
    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::creating(static function (self $person): void {
            if (empty($person->public_id)) {
                $person->public_id = (string) Str::uuid();
            }
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_stub' => 'boolean',
        ];
    }

    /**
     * @return HasMany<PersonName, $this>
     */
    public function names(): HasMany
    {
        return $this->hasMany(PersonName::class, 'person_id');
    }

    /**
     * @return HasMany<PersonRole, $this>
     */
    public function roles(): HasMany
    {
        return $this->hasMany(PersonRole::class, 'person_id');
    }

    /**
     * @return BelongsTo<RawRecord, $this>
     */
    public function rawRecord(): BelongsTo
    {
        return $this->belongsTo(RawRecord::class, 'raw_record_id');
    }
}
