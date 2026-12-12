<?php

declare(strict_types=1);

namespace App\Services\Outbox;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Throwable;

final class OutboxWakeUpDispatcher
{
    public const CHANNEL = 'eh:outbox:wakeup';

    public function dispatchAfterCommit(string $reason = 'canonical_write'): void
    {
        DB::afterCommit(static function () use ($reason): void {
            try {
                Redis::connection('state')->publish(self::CHANNEL, $reason);
            } catch (Throwable $e) {
                // Outbox polling guarantees eventual processing even when wake-up fails.
                Log::warning('Outbox wake-up signal failed; polling fallback will consume event.', [
                    'reason' => $reason,
                    'error' => $e->getMessage(),
                ]);
            }
        });
    }
}
