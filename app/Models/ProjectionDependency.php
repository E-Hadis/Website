<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $source_type
 * @property int $source_id
 * @property string $dependent_entity_type
 * @property int $dependent_entity_id
 * @property string $dependent_locale
 * @property string $dependent_kind
 */
class ProjectionDependency extends Model
{
    public const UPDATED_AT = null;

    /** @var list<string> */
    protected $guarded = ['id'];
}
