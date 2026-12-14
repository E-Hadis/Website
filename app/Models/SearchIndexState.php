<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $index_family
 * @property string $locale_code
 * @property int $generation
 * @property string $collection_name
 * @property string $alias_name
 * @property int $outbox_watermark
 * @property string $status
 * @property int $doc_count
 */
class SearchIndexState extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'search_index_state';

    protected $fillable = [
        'index_family',
        'locale_code',
        'generation',
        'collection_name',
        'alias_name',
        'outbox_watermark',
        'status',
        'doc_count',
        'activated_at',
    ];
}
