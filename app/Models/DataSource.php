<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $key
 * @property string $name
 * @property string|null $provider
 * @property string|null $url
 * @property int|null $license_id
 * @property string $trust_status
 */
class DataSource extends Model
{
    /** @var list<string> */
    protected $guarded = ['id'];

    /**
     * @return BelongsTo<License, $this>
     */
    public function license(): BelongsTo
    {
        return $this->belongsTo(License::class, 'license_id');
    }

    /**
     * @return HasMany<SourceVersion, $this>
     */
    public function versions(): HasMany
    {
        return $this->hasMany(SourceVersion::class, 'source_id');
    }

    /**
     * @return HasMany<ImportMapping, $this>
     */
    public function importMappings(): HasMany
    {
        return $this->hasMany(ImportMapping::class, 'source_id');
    }

    /**
     * @return HasMany<AttributionRecord, $this>
     */
    public function attributionRecords(): HasMany
    {
        return $this->hasMany(AttributionRecord::class, 'data_source_id');
    }
}
