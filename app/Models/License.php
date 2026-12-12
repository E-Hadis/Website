<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $code
 * @property string $name
 * @property string|null $url
 * @property bool $attribution_required
 * @property string|null $attribution_text
 * @property string|null $terms_summary
 * @property bool|null $commercial_allowed
 * @property bool|null $derivatives_allowed
 * @property Carbon|null $reviewed_at
 */
class License extends Model
{
    /** @var list<string> */
    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'attribution_required' => 'boolean',
            'commercial_allowed' => 'boolean',
            'derivatives_allowed' => 'boolean',
            'reviewed_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return HasMany<DataSource, $this>
     */
    public function dataSources(): HasMany
    {
        return $this->hasMany(DataSource::class, 'license_id');
    }

    /**
     * @return HasMany<AttributionRecord, $this>
     */
    public function attributionRecords(): HasMany
    {
        return $this->hasMany(AttributionRecord::class, 'license_id');
    }
}
