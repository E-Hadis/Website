<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $source_version_id
 * @property string $source_table
 * @property string $source_key
 * @property array<string, mixed>|null $raw_json
 * @property string|null $raw_uri
 * @property string $content_hash
 */
class RawRecord extends Model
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
            'raw_json' => 'array',
        ];
    }

    /**
     * @return BelongsTo<SourceVersion, $this>
     */
    public function sourceVersion(): BelongsTo
    {
        return $this->belongsTo(SourceVersion::class, 'source_version_id');
    }

    /**
     * @return HasMany<ImportMapping, $this>
     */
    public function importMappings(): HasMany
    {
        return $this->hasMany(ImportMapping::class, 'raw_record_id');
    }

    /**
     * @return HasMany<ImportIssue, $this>
     */
    public function importIssues(): HasMany
    {
        return $this->hasMany(ImportIssue::class, 'raw_record_id');
    }
}
