<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $source_id
 * @property string $external_version
 * @property string $sha256
 * @property Carbon $retrieved_at
 * @property string|null $raw_uri
 * @property array<string, mixed>|null $manifest_json
 */
class SourceVersion extends Model
{
    public const UPDATED_AT = null;

    /** @var list<string> */
    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'retrieved_at' => 'immutable_datetime',
            'manifest_json' => 'array',
        ];
    }

    /**
     * @return BelongsTo<DataSource, $this>
     */
    public function source(): BelongsTo
    {
        return $this->belongsTo(DataSource::class, 'source_id');
    }

    /**
     * @return HasMany<ImportRun, $this>
     */
    public function importRuns(): HasMany
    {
        return $this->hasMany(ImportRun::class, 'source_version_id');
    }

    /**
     * @return HasMany<RawRecord, $this>
     */
    public function rawRecords(): HasMany
    {
        return $this->hasMany(RawRecord::class, 'source_version_id');
    }
}
