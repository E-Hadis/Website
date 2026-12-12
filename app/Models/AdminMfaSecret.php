<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $user_id
 * @property string $totp_secret_encrypted
 * @property array<int, string> $recovery_codes_hash
 * @property Carbon|null $confirmed_at
 * @property Carbon|null $last_used_at
 */
class AdminMfaSecret extends Model
{
    protected $primaryKey = 'user_id';

    public $incrementing = false;

    /** @var list<string> */
    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'totp_secret_encrypted' => 'encrypted',
            'recovery_codes_hash' => 'array',
            'confirmed_at' => 'immutable_datetime',
            'last_used_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
