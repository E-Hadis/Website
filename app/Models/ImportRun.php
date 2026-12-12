<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $source_version_id
 * @property array<string, mixed>|null $checkpoint_json
 * @property string $state
 * @property array<string, mixed> $counters_json
 * @property string|null $error_summary
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 */
class ImportRun extends Model
{
    /** @var list<string> */
    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'checkpoint_json' => 'array',
            'counters_json' => 'array',
            'started_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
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
     * @return HasMany<ImportIssue, $this>
     */
    public function issues(): HasMany
    {
        return $this->hasMany(ImportIssue::class, 'run_id');
    }
}
