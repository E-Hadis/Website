<?php

declare(strict_types=1);

namespace App\Services\ReadModel;

use Illuminate\Support\Facades\Redis;
use Throwable;

final class RedisCircuitBreaker
{
    /**
     * @var array<string, int>
     */
    private static array $consecutiveFailures = [];

    /**
     * @var array<string, float>
     */
    private static array $openUntil = [];

    public function isOpen(string $connection): bool
    {
        $until = self::$openUntil[$connection] ?? 0.0;
        if ($until <= 0.0) {
            return false;
        }

        if (microtime(true) >= $until) {
            // Half-open window expires naturally so the next probe is allowed.
            unset(self::$openUntil[$connection]);

            return false;
        }

        return true;
    }

    public function assertAvailable(string $connection): void
    {
        if ($this->isOpen($connection)) {
            throw new CacheBackendUnavailableException("Redis circuit breaker is open for [{$connection}].");
        }
    }

    public function recordSuccess(string $connection): void
    {
        self::$consecutiveFailures[$connection] = 0;
        unset(self::$openUntil[$connection]);
    }

    public function recordFailure(string $connection): void
    {
        $threshold = max(1, (int) config('read_models.circuit_breaker.failure_threshold', 5));
        $cooldown = max(1, (int) config('read_models.circuit_breaker.cooldown_seconds', 15));

        $count = (self::$consecutiveFailures[$connection] ?? 0) + 1;
        self::$consecutiveFailures[$connection] = $count;

        if ($count >= $threshold) {
            self::$openUntil[$connection] = microtime(true) + $cooldown;
            $this->mirrorStateToRedis($connection, $count, $cooldown);
        }
    }

    public function failures(string $connection): int
    {
        return self::$consecutiveFailures[$connection] ?? 0;
    }

    public function reset(?string $connection = null): void
    {
        if ($connection === null) {
            self::$consecutiveFailures = [];
            self::$openUntil = [];

            return;
        }

        unset(self::$consecutiveFailures[$connection], self::$openUntil[$connection]);
    }

    private function mirrorStateToRedis(string $connection, int $failures, int $cooldownSeconds): void
    {
        if ($connection === 'state') {
            return;
        }

        try {
            $stateKey = CacheKey::circuitBreaker($connection);
            Redis::connection('state')->setex($stateKey, $cooldownSeconds, (string) $failures);
        } catch (Throwable) {
            // Telemetry mirroring must never mask the primary circuit breaker state.
        }
    }
}
