<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $public_id
 * @property string $global_number
 * @property int|null $preferred_text_id
 * @property string $state
 * @property string $completeness
 * @property int $revision
 */
class Hadith extends Model
{
    /** @var list<string> */
    protected $guarded = ['id'];

    /**
     * @return BelongsTo<HadithText, $this>
     */
    public function preferredText(): BelongsTo
    {
        return $this->belongsTo(HadithText::class, 'preferred_text_id');
    }

    /**
     * @return HasMany<HadithGroupMember, $this>
     */
    public function groupMembers(): HasMany
    {
        return $this->hasMany(HadithGroupMember::class, 'hadith_id');
    }
}
