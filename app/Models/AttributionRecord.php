<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $data_source_id
 * @property int|null $source_version_id
 * @property int $license_id
 * @property string $target_type
 * @property int $target_id
 * @property string $attribution_text
 * @property string $rights_state
 */
class AttributionRecord extends Model
{
    /** @var list<string> */
    protected $guarded = ['id'];

    /**
     * @return BelongsTo<DataSource, $this>
     */
    public function dataSource(): BelongsTo
    {
        return $this->belongsTo(DataSource::class, 'data_source_id');
    }

    /**
     * @return BelongsTo<SourceVersion, $this>
     */
    public function sourceVersion(): BelongsTo
    {
        return $this->belongsTo(SourceVersion::class, 'source_version_id');
    }

    /**
     * @return BelongsTo<License, $this>
     */
    public function license(): BelongsTo
    {
        return $this->belongsTo(License::class, 'license_id');
    }
}
