<?php

declare(strict_types=1);

namespace App\Services\ReadModel;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Throwable;

final class ProjectionMetrics
{
    private const REDIS_HASH = 'eh:metrics:projection';

    public function increment(string $metric, int $by = 1): void
    {
        if ($by === 0) {
            return;
        }

        try {
            Redis::connection('state')->command('hincrby', [self::REDIS_HASH, $metric, $by]);
        } catch (Throwable) {
            // Metrics failures must never interrupt worker progress.
        }
    }

    public function recordLagMs(float $lagMs): void
    {
        try {
            Redis::connection('state')->command('hset', [self::REDIS_HASH, 'last_lag_ms', (string) round($lagMs, 2)]);
        } catch (Throwable) {
            // Metrics failures must never interrupt worker progress.
        }
    }

    /**
     * @return array<string, int|float>
     */
    public function snapshot(): array
    {
        $counters = [
            'events_processed' => 0,
            'snapshots_written' => 0,
            'snapshots_deduped' => 0,
            'redis_head_switches' => 0,
            'redis_failures' => 0,
            'dead_letters' => 0,
            'last_lag_ms' => 0.0,
            'pending_outbox_events' => 0,
            'failed_redis_sinks' => 0,
            'dead_letter_sinks' => 0,
        ];

        try {
            $raw = Redis::connection('state')->command('hgetall', [self::REDIS_HASH]);
            if (is_array($raw)) {
                foreach ($raw as $k => $v) {
                    if ($k === 'last_lag_ms') {
                        $counters[$k] = (float) $v;
                    } elseif (array_key_exists((string) $k, $counters)) {
                        $counters[(string) $k] = (int) $v;
                    }
                }
            }
        } catch (Throwable) {
            // Ignore transient metrics read errors.
        }

        $counters['pending_outbox_events'] = DB::connection('pgsql_direct')
            ->table('outbox_events')
            ->whereNull('processed_at')
            ->count();

        $counters['failed_redis_sinks'] = DB::connection('pgsql_direct')
            ->table('outbox_sink_states')
            ->where('sink_name', 'redis')
            ->where('state', 'failed')
            ->count();

        $counters['dead_letter_sinks'] = DB::connection('pgsql_direct')
            ->table('outbox_sink_states')
            ->where('state', 'dead_letter')
            ->count();

        return $counters;
    }

    public function reset(): void
    {
        try {
            Redis::connection('state')->command('del', [[self::REDIS_HASH]]);
        } catch (Throwable) {
            // Ignore cleanup failure.
        }
    }
}
