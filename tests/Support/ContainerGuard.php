<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

final class ContainerGuard
{
    private static bool $handshakesVerified = false;

    public static function resetHandshakeCache(): void
    {
        self::$handshakesVerified = false;
    }

    public static function assertRealServicesConfigured(): void
    {
        $dbConnection = (string) config('database.default');
        $dbDriver = (string) config("database.connections.{$dbConnection}.driver");

        if ($dbConnection === 'sqlite' || $dbDriver === 'sqlite' || $dbDriver === '') {
            throw new RuntimeException(sprintf(
                'SQLite/in-memory database is forbidden in integration tests (got connection=%s, driver=%s).',
                $dbConnection,
                $dbDriver
            ));
        }

        $cacheStore = (string) config('cache.default');
        $cacheDriver = (string) config("cache.stores.{$cacheStore}.driver");

        if (in_array($cacheStore, ['array', 'file', 'null'], true) || in_array($cacheDriver, ['array', 'file', 'null', ''], true)) {
            throw new RuntimeException(sprintf(
                'In-memory/file cache driver is forbidden in integration tests (got store=%s, driver=%s).',
                $cacheStore,
                $cacheDriver
            ));
        }

        $queueConnection = (string) config('queue.default');
        $queueDriver = (string) config("queue.connections.{$queueConnection}.driver");

        if (in_array($queueConnection, ['sync', 'null'], true) || in_array($queueDriver, ['sync', 'null', ''], true)) {
            throw new RuntimeException(sprintf(
                'Sync/null queue driver is forbidden in integration tests (got connection=%s, driver=%s).',
                $queueConnection,
                $queueDriver
            ));
        }

        $sessionDriver = (string) config('session.driver');

        if (in_array($sessionDriver, ['array', 'file'], true)) {
            throw new RuntimeException(sprintf(
                'Array/file session driver is forbidden in integration tests (got driver=%s).',
                $sessionDriver
            ));
        }
    }

    public static function verifyLiveHandshakes(bool $force = false): void
    {
        if (self::$handshakesVerified && ! $force) {
            return;
        }

        try {
            $pgVersionRow = DB::connection('pgsql_direct')->selectOne('SELECT version() AS v');
            $pgVersion = (string) ($pgVersionRow->v ?? '');

            if (! str_contains($pgVersion, 'PostgreSQL')) {
                throw new RuntimeException("Unexpected PostgreSQL version response: {$pgVersion}");
            }

            DB::connection('pgsql')->selectOne('SELECT 1 AS ok');

            foreach (['cache', 'queue', 'state'] as $redisConn) {
                $pong = Redis::connection($redisConn)->ping();
                if ($pong !== true && ! str_contains((string) $pong, 'PONG')) {
                    throw new RuntimeException("Redis connection '{$redisConn}' failed PING handshake.");
                }
            }

            $typesenseUrl = sprintf(
                '%s://%s:%d/health',
                (string) config('search.typesense.protocol', 'http'),
                (string) config('search.typesense.host', 'typesense'),
                (int) config('search.typesense.port', 8108),
            );
            $health = Http::timeout(3)->get($typesenseUrl);

            if (! $health->successful() || ($health->json('ok') !== true)) {
                throw new RuntimeException("Typesense health handshake failed at {$typesenseUrl} (status {$health->status()}).");
            }

            $sharedRoot = (string) config('filesystems.disks.shared.root');
            if ($sharedRoot === '' || (! is_dir($sharedRoot) && ! mkdir($sharedRoot, 0775, true)) || ! is_writable($sharedRoot)) {
                throw new RuntimeException("Shared storage volume path is not writable: {$sharedRoot}");
            }

            Storage::disk('shared');
        } catch (Throwable $e) {
            throw new RuntimeException('Real service container handshake failed: '.$e->getMessage(), 0, $e);
        }

        self::$handshakesVerified = true;
    }
}
