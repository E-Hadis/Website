<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $entity_type
 * @property string $old_public_id
 * @property string|null $replacement_id
 * @property string $action
 * @property string $reason
 */
class EntityRedirect extends Model
{
    public const UPDATED_AT = null;

    /** @var list<string> */
    protected $guarded = ['id'];
}
