<?php

declare(strict_types=1);

namespace App\Services\ReadModel;

use Illuminate\Redis\Connections\Connection;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Throwable;

final class ReadModelStore
{
    private const LUA_ATOMIC_READ_FULL = <<<'LUA'
local h = redis.call('HMGET', KEYS[1], 'revision', 'status', 'payload_key')
if h[1] ~= false and h[1] ~= nil then
    if h[2] == 'withdrawn' or h[2] == 'tombstone' then
        return {'TOMBSTONE', '', '', '', tostring(h[1])}
    end
    local pkey = h[3]
    if pkey ~= false and pkey ~= nil and pkey ~= '' then
        local p = redis.call('HMGET', pkey, 'body', 'etag', 'content_digest', 'revision')
        if p[1] ~= false and p[1] ~= nil and p[2] ~= false and p[2] ~= nil then
            return {'HIT', p[1], p[2], p[3] or '', p[4] or tostring(h[1])}
        end
    end
end
local n = redis.call('HMGET', KEYS[2], 'is_negative', 'revision')
if n[1] == '1' then
    return {'NEGATIVE_HIT', '', '', '', n[2] or '0'}
end
return {'MISS'}
LUA;

    private const LUA_ATOMIC_READ_ETAG = <<<'LUA'
local h = redis.call('HMGET', KEYS[1], 'revision', 'status', 'payload_key')
if h[1] ~= false and h[1] ~= nil then
    if h[2] == 'withdrawn' or h[2] == 'tombstone' then
        return {'TOMBSTONE', '', '', tostring(h[1])}
    end
    local pkey = h[3]
    if pkey ~= false and pkey ~= nil and pkey ~= '' then
        local p = redis.call('HMGET', pkey, 'etag', 'content_digest', 'revision')
        if p[1] ~= false and p[1] ~= nil then
            return {'HIT', p[1], p[2] or '', p[3] or tostring(h[1])}
        end
    end
end
local n = redis.call('HMGET', KEYS[2], 'is_negative', 'revision')
if n[1] == '1' then
    return {'NEGATIVE_HIT', '', '', n[2] or '0'}
end
return {'MISS'}
LUA;

    private const LUA_MONOTONIC_HEAD_SWITCH = <<<'LUA'
local cur_rev = tonumber(redis.call('HGET', KEYS[1], 'revision') or '0') or 0
local cur_status = redis.call('HGET', KEYS[1], 'status') or ''
local new_rev = tonumber(ARGV[1])
if new_rev == nil then
    return {0, cur_rev, cur_status}
end
if new_rev < cur_rev then
    return {0, cur_rev, cur_status}
end
if new_rev == cur_rev then
    if not ((ARGV[2] == 'withdrawn' or ARGV[2] == 'tombstone') and cur_status ~= ARGV[2]) then
        return {0, cur_rev, cur_status}
    end
end
redis.call('HSET', KEYS[1], 'revision', tostring(new_rev), 'status', ARGV[2], 'payload_key', ARGV[3])
local ttl = tonumber(ARGV[4]) or 0
if ttl > 0 then
    redis.call('EXPIRE', KEYS[1], ttl)
end
return {1, new_rev, ARGV[2]}
LUA;

    private const LUA_PUT_PAYLOAD = <<<'LUA'
redis.call('HSET', KEYS[1], 'body', ARGV[1], 'etag', ARGV[2], 'content_digest', ARGV[3], 'revision', ARGV[4])
local ttl = tonumber(ARGV[5]) or 0
if ttl > 0 then
    redis.call('EXPIRE', KEYS[1], ttl)
end
return 1
LUA;

    private const LUA_PUT_NEGATIVE = <<<'LUA'
redis.call('HSET', KEYS[1], 'is_negative', '1', 'revision', ARGV[1])
local ttl = tonumber(ARGV[2]) or 45
if ttl > 0 then
    redis.call('EXPIRE', KEYS[1], ttl)
end
return 1
LUA;

    private const LUA_SAFE_UNLOCK = <<<'LUA'
if redis.call('GET', KEYS[1]) == ARGV[1] then
    return redis.call('DEL', KEYS[1])
end
return 0
LUA;

    private const LUA_BATCH_HMGET = <<<'LUA'
local results = {}
for i = 1, #KEYS do
    results[i] = redis.call('HMGET', KEYS[i], 'body', 'etag', 'content_digest', 'revision')
end
return results
LUA;

    private const LUA_ATOMIC_READ_DIRECT = <<<'LUA'
local p = redis.call('HMGET', KEYS[1], 'body', 'etag', 'content_digest', 'revision')
if p[1] ~= false and p[1] ~= nil and p[2] ~= false and p[2] ~= nil then
    return {'HIT', p[1], p[2], p[3] or '', p[4] or '0'}
end
local n = redis.call('HMGET', KEYS[2], 'is_negative', 'revision')
if n[1] == '1' then
    return {'NEGATIVE_HIT', '', '', '', n[2] or '0'}
end
return {'MISS'}
LUA;

    private const LUA_PUT_DIRECT_MONOTONIC = <<<'LUA'
local cur_rev = tonumber(redis.call('HGET', KEYS[1], 'revision') or '0') or 0
local new_rev = tonumber(ARGV[4]) or 0
if new_rev < cur_rev then
    return 0
end
redis.call('HSET', KEYS[1], 'body', ARGV[1], 'etag', ARGV[2], 'content_digest', ARGV[3], 'revision', ARGV[4])
local ttl = tonumber(ARGV[5]) or 0
if ttl > 0 then
    redis.call('EXPIRE', KEYS[1], ttl)
end
redis.call('DEL', KEYS[2])
return 1
LUA;

    public function __construct(
        private readonly RedisCircuitBreaker $circuitBreaker,
        private readonly ?SnapshotRecoveryInterface $snapshotRecovery = null,
    ) {}

    public function withRecovery(SnapshotRecoveryInterface $recovery): self
    {
        return new self($this->circuitBreaker, $recovery);
    }

    public function atomicReadFull(
        string $entityType,
        int|string $entityId,
        string $locale = 'global',
        string $projectionKind = 'detail',
    ): ReadModelPayload {
        $headCacheKey = CacheKey::headCache($entityType, $entityId, $locale, $projectionKind);
        $negativeKey = CacheKey::negative($entityType, $entityId, $locale, $projectionKind);

        $raw = $this->evalScript('cache', self::LUA_ATOMIC_READ_FULL, 2, [$headCacheKey, $negativeKey]);
        if (! is_array($raw) || ! isset($raw[0])) {
            return ReadModelPayload::miss();
        }

        return match ((string) $raw[0]) {
            ReadModelPayload::STATUS_HIT => ReadModelPayload::hit(
                body: (string) ($raw[1] ?? ''),
                etag: (string) ($raw[2] ?? ''),
                contentDigest: (string) ($raw[3] ?? ''),
                revision: (int) ($raw[4] ?? 0),
            ),
            ReadModelPayload::STATUS_NEGATIVE_HIT => ReadModelPayload::negativeHit((int) ($raw[4] ?? 0)),
            ReadModelPayload::STATUS_TOMBSTONE => ReadModelPayload::tombstone((int) ($raw[4] ?? 0)),
            default => ReadModelPayload::miss(),
        };
    }

    public function atomicReadEtag(
        string $entityType,
        int|string $entityId,
        string $locale = 'global',
        string $projectionKind = 'detail',
    ): ReadModelPayload {
        $headCacheKey = CacheKey::headCache($entityType, $entityId, $locale, $projectionKind);
        $negativeKey = CacheKey::negative($entityType, $entityId, $locale, $projectionKind);

        $raw = $this->evalScript('cache', self::LUA_ATOMIC_READ_ETAG, 2, [$headCacheKey, $negativeKey]);
        if (! is_array($raw) || ! isset($raw[0])) {
            return ReadModelPayload::miss();
        }

        return match ((string) $raw[0]) {
            ReadModelPayload::STATUS_HIT => ReadModelPayload::hit(
                body: '',
                etag: (string) ($raw[1] ?? ''),
                contentDigest: (string) ($raw[2] ?? ''),
                revision: (int) ($raw[3] ?? 0),
            ),
            ReadModelPayload::STATUS_NEGATIVE_HIT => ReadModelPayload::negativeHit((int) ($raw[3] ?? 0)),
            ReadModelPayload::STATUS_TOMBSTONE => ReadModelPayload::tombstone((int) ($raw[3] ?? 0)),
            default => ReadModelPayload::miss(),
        };
    }

    public function atomicReadDirect(string $key, string $negativeKey): ReadModelPayload
    {
        $raw = $this->evalScript('cache', self::LUA_ATOMIC_READ_DIRECT, 2, [$key, $negativeKey]);
        if (! is_array($raw) || ! isset($raw[0])) {
            return ReadModelPayload::miss();
        }

        return match ((string) $raw[0]) {
            ReadModelPayload::STATUS_HIT => ReadModelPayload::hit(
                body: (string) ($raw[1] ?? ''),
                etag: (string) ($raw[2] ?? ''),
                contentDigest: (string) ($raw[3] ?? ''),
                revision: (int) ($raw[4] ?? 0),
            ),
            ReadModelPayload::STATUS_NEGATIVE_HIT => ReadModelPayload::negativeHit((int) ($raw[4] ?? 0)),
            default => ReadModelPayload::miss(),
        };
    }

    public function putDirectMonotonic(
        string $key,
        string $negativeKey,
        string $body,
        string $etag,
        string $contentDigest,
        int $revision,
        ?int $ttlSeconds = null,
    ): bool {
        $ttl = $ttlSeconds ?? $this->detailTtlWithJitter();
        $res = $this->evalScript(
            'cache',
            self::LUA_PUT_DIRECT_MONOTONIC,
            2,
            [$key, $negativeKey, $body, $etag, $contentDigest, (string) $revision, (string) $ttl],
        );

        return (int) $res === 1;
    }

    public function putDirectNegative(string $negativeKey, int $revision = 0, ?int $ttlSeconds = null): int
    {
        $min = max(30, (int) config('read_models.ttl_seconds.negative_cache_min', 30));
        $max = max($min, (int) config('read_models.ttl_seconds.negative_cache_max', 60));
        $ttl = max($min, min($max, $ttlSeconds ?? random_int($min, $max)));

        $this->evalScript('cache', self::LUA_PUT_NEGATIVE, 1, [$negativeKey, (string) $revision, (string) $ttl]);

        return $ttl;
    }

    public function getPreSerialized(
        string $entityType,
        int|string $entityId,
        string $locale = 'global',
        string $projectionKind = 'detail',
        ?SnapshotRecoveryInterface $recovery = null,
    ): ReadModelPayload {
        $hit = $this->atomicReadFull($entityType, $entityId, $locale, $projectionKind);
        if (! $hit->isMiss()) {
            return $hit;
        }

        return $this->recoverWithSingleFlight(
            entityType: $entityType,
            entityId: $entityId,
            locale: $locale,
            projectionKind: $projectionKind,
            etagOnly: false,
            recovery: $recovery ?? $this->snapshotRecovery,
        );
    }

    public function getMetaForEtag(
        string $entityType,
        int|string $entityId,
        string $locale = 'global',
        string $projectionKind = 'detail',
        ?SnapshotRecoveryInterface $recovery = null,
    ): ReadModelPayload {
        $hit = $this->atomicReadEtag($entityType, $entityId, $locale, $projectionKind);
        if (! $hit->isMiss()) {
            return $hit;
        }

        return $this->recoverWithSingleFlight(
            entityType: $entityType,
            entityId: $entityId,
            locale: $locale,
            projectionKind: $projectionKind,
            etagOnly: true,
            recovery: $recovery ?? $this->snapshotRecovery,
        );
    }

    public function putPayload(
        string $payloadKey,
        string $body,
        string $etag,
        string $contentDigest,
        int $revision,
        ?int $ttlSeconds = null,
    ): void {
        $ttl = $ttlSeconds ?? $this->detailTtlWithJitter();

        $this->evalScript(
            'cache',
            self::LUA_PUT_PAYLOAD,
            1,
            [$payloadKey, $body, $etag, $contentDigest, (string) $revision, (string) $ttl],
        );
    }

    public function switchHeadMonotonic(
        string $entityType,
        int|string $entityId,
        string $locale,
        string $projectionKind,
        int $newRevision,
        string $status,
        string $payloadKey,
        ?int $cacheTtlSeconds = null,
    ): bool {
        $durableHeadKey = CacheKey::head($entityType, $entityId, $locale, $projectionKind);
        $stateResult = $this->evalScript(
            'state',
            self::LUA_MONOTONIC_HEAD_SWITCH,
            1,
            [$durableHeadKey, (string) $newRevision, $status, $payloadKey, '0'],
        );

        $accepted = is_array($stateResult) && (int) ($stateResult[0] ?? 0) === 1;
        if (! $accepted) {
            return false;
        }

        $ttl = $cacheTtlSeconds ?? $this->detailTtlWithJitter();
        $headCacheKey = CacheKey::headCache($entityType, $entityId, $locale, $projectionKind);

        $this->evalScript(
            'cache',
            self::LUA_MONOTONIC_HEAD_SWITCH,
            1,
            [$headCacheKey, (string) $newRevision, $status, $payloadKey, (string) $ttl],
        );

        if ($status === 'published') {
            $this->invalidateNegativeCache($entityType, $entityId, $locale, $projectionKind);
        }

        return true;
    }

    public function putNegativeCache(
        string $entityType,
        int|string $entityId,
        string $locale = 'global',
        string $projectionKind = 'detail',
        int $revision = 0,
        ?int $ttlSeconds = null,
    ): int {
        $min = max(30, (int) config('read_models.ttl_seconds.negative_cache_min', 30));
        $max = max($min, (int) config('read_models.ttl_seconds.negative_cache_max', 60));
        $ttl = $ttlSeconds ?? random_int($min, $max);
        $ttl = max($min, min($max, $ttl));

        $negativeKey = CacheKey::negative($entityType, $entityId, $locale, $projectionKind);
        $this->evalScript('cache', self::LUA_PUT_NEGATIVE, 1, [$negativeKey, (string) $revision, (string) $ttl]);

        return $ttl;
    }

    public function invalidateNegativeCache(
        string $entityType,
        int|string $entityId,
        string $locale = 'global',
        string $projectionKind = 'detail',
    ): void {
        $negativeKey = CacheKey::negative($entityType, $entityId, $locale, $projectionKind);

        $this->runOnConnection('cache', static fn (Connection $conn): mixed => $conn->command('del', [[$negativeKey]]));
    }

    public function acquireLock(string $targetKey, ?int $ttlMs = null): ?string
    {
        $ttl = $ttlMs ?? max(500, (int) config('read_models.single_flight.lock_ttl_ms', 10000));
        $lockKey = CacheKey::lock($targetKey);
        $token = (string) Str::uuid();

        $acquired = $this->runOnConnection(
            'state',
            static fn (Connection $conn): mixed => $conn->command('set', [$lockKey, $token, ['NX', 'PX' => $ttl]])
        );

        return $acquired === true || $acquired === 'OK' ? $token : null;
    }

    public function safeUnlock(string $targetKey, string $token): bool
    {
        $lockKey = CacheKey::lock($targetKey);
        $deleted = $this->evalScript('state', self::LUA_SAFE_UNLOCK, 1, [$lockKey, $token]);

        return (int) $deleted === 1;
    }

    /**
     * @return array{revision: int, status: string, payload_key: string}|null
     */
    public function readDurableHead(
        string $entityType,
        int|string $entityId,
        string $locale = 'global',
        string $projectionKind = 'detail',
    ): ?array {
        $headKey = CacheKey::head($entityType, $entityId, $locale, $projectionKind);
        $values = $this->runOnConnection(
            'state',
            static fn (Connection $conn): mixed => $conn->command('hmget', [$headKey, ['revision', 'status', 'payload_key']])
        );

        if (! is_array($values)) {
            return null;
        }

        $revision = (int) ($values['revision'] ?? $values[0] ?? 0);
        if ($revision <= 0) {
            return null;
        }

        return [
            'revision' => $revision,
            'status' => (string) ($values['status'] ?? $values[1] ?? ''),
            'payload_key' => (string) ($values['payload_key'] ?? $values[2] ?? ''),
        ];
    }

    /**
     * @param  array<int, string>  $payloadKeys
     * @return array<string, ?ReadModelPayload>
     */
    public function pipelineHmget(array $payloadKeys, int $batchLimit = 64): array
    {
        if ($payloadKeys === []) {
            return [];
        }

        $uniqueKeys = array_values(array_unique($payloadKeys));
        $output = array_fill_keys($uniqueKeys, null);

        foreach ($this->groupKeysBySlot($uniqueKeys, $batchLimit) as $group) {
            $rawRows = $this->evalScript('cache', self::LUA_BATCH_HMGET, count($group), $group);
            if (! is_array($rawRows)) {
                continue;
            }

            foreach ($group as $idx => $key) {
                $row = $rawRows[$idx] ?? null;
                if (! is_array($row)) {
                    continue;
                }

                $body = $row[0] ?? null;
                $etag = $row[1] ?? null;
                if (! is_string($body) || ! is_string($etag)) {
                    continue;
                }

                $output[$key] = ReadModelPayload::hit(
                    body: $body,
                    etag: $etag,
                    contentDigest: (string) ($row[2] ?? ''),
                    revision: (int) ($row[3] ?? 0),
                );
            }
        }

        return $output;
    }

    /**
     * @param  array<int, string>  $keys
     * @return array<string, ?string>
     */
    public function mgetBatch(array $keys, int $batchLimit = 64): array
    {
        if ($keys === []) {
            return [];
        }

        $uniqueKeys = array_values(array_unique($keys));
        $output = array_fill_keys($uniqueKeys, null);

        foreach ($this->groupKeysBySlot($uniqueKeys, $batchLimit) as $group) {
            $values = $this->runOnConnection(
                'cache',
                static fn (Connection $conn): mixed => $conn->command('mget', [$group])
            );

            if (! is_array($values)) {
                continue;
            }

            foreach ($group as $idx => $key) {
                $val = $values[$idx] ?? null;
                $output[$key] = is_string($val) ? $val : null;
            }
        }

        return $output;
    }

    public function detailTtlWithJitter(): int
    {
        $min = max(60, (int) config('read_models.ttl_seconds.detail_min', 7 * 86400));
        $max = max($min, (int) config('read_models.ttl_seconds.detail_max', 30 * 86400));
        $base = random_int($min, $max);
        $jitterMax = max(1, (int) floor($base * 0.10));

        return $base + random_int(0, $jitterMax);
    }

    private function recoverWithSingleFlight(
        string $entityType,
        int|string $entityId,
        string $locale,
        string $projectionKind,
        bool $etagOnly,
        ?SnapshotRecoveryInterface $recovery,
    ): ReadModelPayload {
        if ($recovery === null || ! is_numeric($entityId)) {
            return ReadModelPayload::miss();
        }

        $lockTarget = CacheKey::headCache($entityType, $entityId, $locale, $projectionKind);
        $token = $this->acquireLock($lockTarget);

        if ($token === null) {
            return $this->waitAndRetryCacheHit($entityType, $entityId, $locale, $projectionKind, $etagOnly, $recovery);
        }

        try {
            // Double-check after acquiring the lock so a follower never hits Postgres twice.
            $secondCheck = $etagOnly
                ? $this->atomicReadEtag($entityType, $entityId, $locale, $projectionKind)
                : $this->atomicReadFull($entityType, $entityId, $locale, $projectionKind);

            if (! $secondCheck->isMiss()) {
                return $secondCheck;
            }

            $snapshot = $recovery->findLatest($entityType, (int) $entityId, $locale, $projectionKind);

            return $this->hydrateRecoveredSnapshot(
                entityType: $entityType,
                entityId: $entityId,
                locale: $locale,
                projectionKind: $projectionKind,
                etagOnly: $etagOnly,
                snapshot: $snapshot,
            );
        } finally {
            $this->safeUnlock($lockTarget, $token);
        }
    }

    private function waitAndRetryCacheHit(
        string $entityType,
        int|string $entityId,
        string $locale,
        string $projectionKind,
        bool $etagOnly,
        SnapshotRecoveryInterface $recovery,
    ): ReadModelPayload {
        $maxWaitMs = max(100, (int) config('read_models.single_flight.wait_ms', 1500));
        $deadline = microtime(true) + ($maxWaitMs / 1000.0);

        while (microtime(true) < $deadline) {
            usleep(random_int(30_000, 90_000));

            $res = $etagOnly
                ? $this->atomicReadEtag($entityType, $entityId, $locale, $projectionKind)
                : $this->atomicReadFull($entityType, $entityId, $locale, $projectionKind);

            if (! $res->isMiss()) {
                return $res;
            }
        }

        // Fallback bounded lock retry if the original holder timed out.
        $lockTarget = CacheKey::headCache($entityType, $entityId, $locale, $projectionKind);
        $retryToken = $this->acquireLock($lockTarget);
        if ($retryToken === null) {
            return $etagOnly
                ? $this->atomicReadEtag($entityType, $entityId, $locale, $projectionKind)
                : $this->atomicReadFull($entityType, $entityId, $locale, $projectionKind);
        }

        try {
            $recheck = $etagOnly
                ? $this->atomicReadEtag($entityType, $entityId, $locale, $projectionKind)
                : $this->atomicReadFull($entityType, $entityId, $locale, $projectionKind);
            if (! $recheck->isMiss()) {
                return $recheck;
            }

            $snapshot = $recovery->findLatest($entityType, (int) $entityId, $locale, $projectionKind);

            return $this->hydrateRecoveredSnapshot(
                entityType: $entityType,
                entityId: $entityId,
                locale: $locale,
                projectionKind: $projectionKind,
                etagOnly: $etagOnly,
                snapshot: $snapshot,
            );
        } finally {
            $this->safeUnlock($lockTarget, $retryToken);
        }
    }

    private function hydrateRecoveredSnapshot(
        string $entityType,
        int|string $entityId,
        string $locale,
        string $projectionKind,
        bool $etagOnly,
        ?SnapshotRecord $snapshot,
    ): ReadModelPayload {
        if ($snapshot === null) {
            $this->putNegativeCache($entityType, $entityId, $locale, $projectionKind);

            return ReadModelPayload::negativeHit();
        }

        $payloadKey = $snapshot->payloadKey
            ?? CacheKey::payload($entityType, $entityId, $locale, $projectionKind, $snapshot->revision);

        if ($snapshot->isWithdrawn || $snapshot->status !== 'published') {
            $this->repairCacheHead(
                entityType: $entityType,
                entityId: $entityId,
                locale: $locale,
                projectionKind: $projectionKind,
                revision: $snapshot->revision,
                status: 'withdrawn',
                payloadKey: $payloadKey,
            );

            return ReadModelPayload::tombstone($snapshot->revision);
        }

        $this->putPayload(
            payloadKey: $payloadKey,
            body: $snapshot->body,
            etag: $snapshot->etag,
            contentDigest: $snapshot->contentDigest,
            revision: $snapshot->revision,
        );

        $this->repairCacheHead(
            entityType: $entityType,
            entityId: $entityId,
            locale: $locale,
            projectionKind: $projectionKind,
            revision: $snapshot->revision,
            status: 'published',
            payloadKey: $payloadKey,
        );

        return ReadModelPayload::hit(
            body: $etagOnly ? '' : $snapshot->body,
            etag: $snapshot->etag,
            contentDigest: $snapshot->contentDigest,
            revision: $snapshot->revision,
        );
    }

    /**
     * Advances durable head monotonically if newer, and repairs evicted head_cache on redis-cache
     * when durable head on redis-state matches the snapshot revision and status.
     */
    public function repairCacheHead(
        string $entityType,
        int|string $entityId,
        string $locale,
        string $projectionKind,
        int $revision,
        string $status,
        string $payloadKey,
        ?int $cacheTtlSeconds = null,
    ): bool {
        $durableHeadKey = CacheKey::head($entityType, $entityId, $locale, $projectionKind);
        $stateResult = $this->evalScript(
            'state',
            self::LUA_MONOTONIC_HEAD_SWITCH,
            1,
            [$durableHeadKey, (string) $revision, $status, $payloadKey, '0'],
        );

        $stateRev = is_array($stateResult) ? (int) ($stateResult[1] ?? 0) : 0;
        $stateStatus = is_array($stateResult) ? (string) ($stateResult[2] ?? '') : '';

        // If redis-state already holds a strictly newer revision, never downgrade head_cache.
        if ($stateRev > $revision) {
            return false;
        }

        if ($stateRev === $revision && $stateStatus === $status) {
            $headCacheKey = CacheKey::headCache($entityType, $entityId, $locale, $projectionKind);
            $ttl = $cacheTtlSeconds ?? $this->detailTtlWithJitter();

            $this->evalScript(
                'cache',
                self::LUA_MONOTONIC_HEAD_SWITCH,
                1,
                [$headCacheKey, (string) $revision, $status, $payloadKey, (string) $ttl],
            );

            if ($status === 'published') {
                $this->invalidateNegativeCache($entityType, $entityId, $locale, $projectionKind);
            }

            return true;
        }

        return false;
    }

    /**
     * @param  array<int, string>  $args
     */
    private function evalScript(string $connectionName, string $script, int $numKeys, array $args): mixed
    {
        $sha = sha1($script);

        return $this->runOnConnection($connectionName, static function (Connection $conn) use ($sha, $script, $numKeys, $args): mixed {
            try {
                $result = $conn->command('evalsha', [$sha, $args, $numKeys]);
                if ($result !== false) {
                    return $result;
                }

                $client = $conn->client();
                if (is_object($client) && method_exists($client, 'getLastError') && str_contains((string) $client->getLastError(), 'NOSCRIPT')) {
                    if (method_exists($client, 'clearLastError')) {
                        $client->clearLastError();
                    }

                    return $conn->command('eval', [$script, $args, $numKeys]);
                }

                return $result;
            } catch (Throwable $e) {
                if (str_contains($e->getMessage(), 'NOSCRIPT')) {
                    return $conn->command('eval', [$script, $args, $numKeys]);
                }

                throw $e;
            }
        });
    }

    /**
     * @template T
     *
     * @param  callable(Connection): T  $callback
     * @return T
     */
    private function runOnConnection(string $connectionName, callable $callback): mixed
    {
        $this->circuitBreaker->assertAvailable($connectionName);

        try {
            $conn = Redis::connection($connectionName);
            $result = $callback($conn);
            $this->circuitBreaker->recordSuccess($connectionName);

            return $result;
        } catch (CacheBackendUnavailableException $e) {
            throw $e;
        } catch (Throwable $e) {
            $this->circuitBreaker->recordFailure($connectionName);
            if ($this->circuitBreaker->isOpen($connectionName)) {
                throw new CacheBackendUnavailableException(
                    "Redis backend [{$connectionName}] unavailable; circuit breaker opened: {$e->getMessage()}",
                    0,
                    $e,
                );
            }

            throw new CacheBackendUnavailableException(
                "Redis backend [{$connectionName}] command failed: {$e->getMessage()}",
                0,
                $e,
            );
        }
    }

    /**
     * Groups keys sharing identical Redis Cluster hash tags together while bounding batch size.
     *
     * @param  array<int, string>  $keys
     * @return array<int, array<int, string>>
     */
    private function groupKeysBySlot(array $keys, int $batchLimit): array
    {
        $limit = max(1, $batchLimit);
        $byTag = [];

        foreach ($keys as $key) {
            if (preg_match('/\{([^}]+)\}/', $key, $matches) === 1) {
                $byTag[$matches[1]][] = $key;
            } else {
                $byTag['__untagged__'][] = $key;
            }
        }

        $batches = [];
        foreach ($byTag as $group) {
            foreach (array_chunk($group, $limit) as $chunk) {
                $batches[] = $chunk;
            }
        }

        return $batches;
    }
}
