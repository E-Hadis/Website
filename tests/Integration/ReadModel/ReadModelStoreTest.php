<?php

declare(strict_types=1);

namespace Tests\Integration\ReadModel;

use App\Services\ReadModel\CacheBackendUnavailableException;
use App\Services\ReadModel\CacheKey;
use App\Services\ReadModel\ReadModelPayload;
use App\Services\ReadModel\ReadModelStore;
use App\Services\ReadModel\RedisCircuitBreaker;
use App\Services\ReadModel\SnapshotRecord;
use App\Services\ReadModel\SnapshotRecoveryInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Tests\Integration\IntegrationTestCase;
use Tests\Support\QueryCounter;
use Tests\Support\RedisMonitor;

final class ReadModelStoreTest extends IntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        app(RedisCircuitBreaker::class)->reset();

        $stateKeys = [];
        $cacheKeys = [];
        foreach ([101 => 'tr', 202 => 'ar', 303 => 'en', 505 => 'tr', 777 => 'tr'] as $id => $locale) {
            $stateKeys[] = CacheKey::head('hadith', $id, $locale, 'detail');
            $headCache = CacheKey::headCache('hadith', $id, $locale, 'detail');
            $stateKeys[] = CacheKey::lock($headCache);
            $cacheKeys[] = $headCache;
            $cacheKeys[] = CacheKey::negative('hadith', $id, $locale, 'detail');
            for ($rev = 1; $rev <= 6; $rev++) {
                $cacheKeys[] = CacheKey::hadith($id, $locale, $rev);
            }
        }

        Redis::connection('state')->command('del', [$stateKeys]);
        Redis::connection('cache')->command('del', [$cacheKeys]);
    }

    public function test_cache_key_patterns_normalize_and_hash_raw_user_inputs(): void
    {
        $rawSlug = '  Sahih AL-Bukhari: /Book 1? ';
        $slugA = CacheKey::slug('TR', 'Book', $rawSlug);
        $slugB = CacheKey::slug('tr', 'book', "sahih al-bukhari: /book 1?\n");

        $this->assertSame($slugA, $slugB);
        $this->assertStringStartsWith('eh:slug:v1:tr:book:', $slugA);
        $this->assertStringNotContainsString('Bukhari', $slugA);
        $this->assertStringNotContainsString('?', $slugA);

        $searchA = CacheKey::search('v2', 'ar', ['q' => '  الصبر   ', 'collection' => [2, 1]]);
        $searchB = CacheKey::search('v2', 'ar', ['collection' => [2, 1], 'q' => 'الصبر']);
        $this->assertSame($searchA, $searchB);

        $this->assertSame('eh:rm:v1:{hadith:42}:ar:3', CacheKey::hadith(42, 'AR', 3));
        $this->assertSame('eh:rm:v1:graph:{graph:9}:2:chain', CacheKey::graph(9, 2, 'chain'));
        $this->assertSame('eh:rm:v1:quran:surah:{surah:1}:uthmani:4', CacheKey::quranSurah(1, 'Uthmani', 4));
        $this->assertSame('eh:rm:v1:quran:meal:{surah:1}:12:uthmani:4', CacheKey::quranMeal(1, 12, 'Uthmani', 4));
        $this->assertSame('eh:rm:v1:quran:surah:{surah:1}:text:uthmani:edition:12:rev:4', CacheKey::quranComparisonEdition(1, 'uthmani', 12, 4));
        $this->assertSame('eh:dict:quran:{dict_quran:tr}:2', CacheKey::dictQuran('tr', 2));
        $this->assertSame('eh:dict:quran:metadata:{dict_quran_meta:kufi}:madinah:1', CacheKey::dictQuranMetadata('kufi', 'madinah', 1));
        $this->assertSame('eh:rm:v1:quran:verse:{verse:255}:relations:3', CacheKey::quranVerseRelations(255, 3));
        $this->assertSame('eh:rm:v1:hadith:{hadith:42}:relations:5', CacheKey::hadithRelations(42, 5));
        $this->assertSame('eh:rm:v1:quran:surah:{surah:2}:related-hadiths:1', CacheKey::quranSurahRelatedHadiths(2, 1));
        $this->assertSame('eh:rm:v1:{person:7}:en:2', CacheKey::person(7, 'en', 2));
        $this->assertSame('eh:rm:v1:{work:3}:tr:1', CacheKey::work(3, 'tr', 1));
        $this->assertSame('eh:rm:v1:{topic:8}:ar:1', CacheKey::topic(8, 'ar', 1));
        $this->assertSame('eh:urls:v1:{hadith:42}:3', CacheKey::urls('hadith', 42, 3));
        $this->assertSame('eh:dict:{dict:g1}:tr', CacheKey::dict('g1', 'tr'));
        $this->assertSame('eh:head:{hadith:42}:tr:detail', CacheKey::head('hadith', 42, 'tr', 'detail'));
        $this->assertSame('eh:rm:v1:quran:audio:{surah:112}:9:2', CacheKey::quranAudio(112, 9, 2));
        $this->assertSame('eh:prayer:diyanet:{prayer_loc:34}:turkey:2026-12-13:1', CacheKey::prayer('diyanet', 34, 'turkey', '2026-12-13', 1));
    }

    public function test_lua_atomic_read_full_and_etag_take_one_round_trip_and_zero_sql(): void
    {
        $store = app(ReadModelStore::class);

        $body = '{"id":101,"title":"Sahih","raw":true}';
        $etag = SnapshotRecord::makeEtag($body);
        $digest = SnapshotRecord::makeDigest($body);
        $payloadKey = CacheKey::hadith(101, 'tr', 1);

        $store->putPayload($payloadKey, $body, $etag, $digest, 1);
        $switched = $store->switchHeadMonotonic('hadith', 101, 'tr', 'detail', 1, 'published', $payloadKey);
        $this->assertTrue($switched);

        // Warm Lua SHA1 script cache on Redis once before asserting 1-round-trip warm reads.
        $store->atomicReadFull('hadith', 101, 'tr', 'detail');
        $store->atomicReadEtag('hadith', 101, 'tr', 'detail');

        $queryReport = QueryCounter::measure(function () use ($store, $body, $etag, $digest): void {
            $fullReport = RedisMonitor::measure(fn (): ReadModelPayload => $store->atomicReadFull('hadith', 101, 'tr', 'detail'));
            $fullReport->assertMaxRedisRoundTrips(1, 'cache');
            $this->assertSame(0, $fullReport->totalCalls('state'));

            /** @var ReadModelPayload $full */
            $full = $fullReport->result();
            $this->assertTrue($full->isHit());
            $this->assertSame($body, $full->body);
            $this->assertSame($etag, $full->etag);
            $this->assertSame($digest, $full->contentDigest);
            $this->assertSame(1, $full->revision);

            $etagReport = RedisMonitor::measure(fn (): ReadModelPayload => $store->atomicReadEtag('hadith', 101, 'tr', 'detail'));
            $etagReport->assertMaxRedisRoundTrips(1, 'cache');

            /** @var ReadModelPayload $meta */
            $meta = $etagReport->result();
            $this->assertTrue($meta->isHit());
            $this->assertSame('', $meta->body);
            $this->assertSame($etag, $meta->etag);
            $this->assertSame(1, $meta->revision);
        });

        $queryReport->assertZeroSql();
    }

    public function test_monotonic_head_switch_rejects_downgrade_and_supports_tombstone_and_safe_unlock(): void
    {
        $store = app(ReadModelStore::class);
        $payload5 = CacheKey::hadith(202, 'ar', 5);
        $payload3 = CacheKey::hadith(202, 'ar', 3);

        $store->putPayload($payload5, '{"rev":5}', '"etag-5"', 'digest-5', 5);
        $this->assertTrue($store->switchHeadMonotonic('hadith', 202, 'ar', 'detail', 5, 'published', $payload5));

        $store->putPayload($payload3, '{"rev":3}', '"etag-3"', 'digest-3', 3);
        $this->assertFalse($store->switchHeadMonotonic('hadith', 202, 'ar', 'detail', 3, 'published', $payload3));
        $this->assertFalse($store->switchHeadMonotonic('hadith', 202, 'ar', 'detail', 5, 'published', $payload5));

        $head = $store->readDurableHead('hadith', 202, 'ar', 'detail');
        $this->assertNotNull($head);
        $this->assertSame(5, $head['revision']);
        $this->assertSame('published', $head['status']);

        // Withdrawal tombstone takes precedence cleanly without leaving stale payload readable.
        $this->assertTrue($store->switchHeadMonotonic('hadith', 202, 'ar', 'detail', 6, 'withdrawn', $payload5));
        $afterWithdraw = $store->atomicReadFull('hadith', 202, 'ar', 'detail');
        $this->assertTrue($afterWithdraw->isWithdrawn());
        $this->assertSame('', $afterWithdraw->body);

        // Token-safe lock release test.
        $lockTarget = CacheKey::headCache('hadith', 202, 'ar', 'detail');
        $token = $store->acquireLock($lockTarget, 5000);
        $this->assertNotNull($token);
        $this->assertNull($store->acquireLock($lockTarget, 5000));
        $this->assertFalse($store->safeUnlock($lockTarget, 'wrong-token'));
        $this->assertTrue($store->safeUnlock($lockTarget, $token));
        $this->assertNotNull($token2 = $store->acquireLock($lockTarget, 5000));
        $this->assertTrue($store->safeUnlock($lockTarget, $token2));
    }

    public function test_negative_cache_separates_miss_from_negative_hit_and_invalidates_on_publish(): void
    {
        $store = app(ReadModelStore::class);

        $this->assertTrue($store->atomicReadFull('hadith', 303, 'en', 'detail')->isMiss());

        $emptyRecovery = new class implements SnapshotRecoveryInterface
        {
            public int $calls = 0;

            public function findLatest(string $entityType, int $entityId, string $locale, string $projectionKind): ?SnapshotRecord
            {
                $this->calls++;

                return null;
            }
        };

        $first = $store->getPreSerialized('hadith', 303, 'en', 'detail', $emptyRecovery);
        $this->assertTrue($first->isNegativeHit());
        $this->assertSame(1, $emptyRecovery->calls);

        $negKey = CacheKey::negative('hadith', 303, 'en', 'detail');
        $ttl = (int) Redis::connection('cache')->command('ttl', [$negKey]);
        $this->assertGreaterThanOrEqual(25, $ttl);
        $this->assertLessThanOrEqual(60, $ttl);

        $second = $store->getPreSerialized('hadith', 303, 'en', 'detail', $emptyRecovery);
        $this->assertTrue($second->isNegativeHit());
        $this->assertSame(1, $emptyRecovery->calls);

        // Publishing rev 1 clears negative cache cleanly.
        $payloadKey = CacheKey::hadith(303, 'en', 1);
        $store->putPayload($payloadKey, '{"id":303}', '"e303"', 'd303', 1);
        $this->assertTrue($store->switchHeadMonotonic('hadith', 303, 'en', 'detail', 1, 'published', $payloadKey));

        $afterPublish = $store->atomicReadFull('hadith', 303, 'en', 'detail');
        $this->assertTrue($afterPublish->isHit());
        $this->assertSame('{"id":303}', $afterPublish->body);
    }

    public function test_concurrent_single_flight_allows_only_one_recovery_query_under_real_multiprocess_contention(): void
    {
        $counterKey = 'eh:test:sf_recovery_calls:777';
        Redis::connection('state')->del([$counterKey]);

        $script = <<<'PHP'
require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$recovery = new class implements App\Services\ReadModel\SnapshotRecoveryInterface {
    public function findLatest(string $entityType, int $entityId, string $locale, string $projectionKind): ?App\Services\ReadModel\SnapshotRecord
    {
        Illuminate\Support\Facades\Redis::connection('state')->command('incr', ['eh:test:sf_recovery_calls:777']);
        Illuminate\Support\Facades\DB::connection('pgsql')->select('SELECT 1');
        usleep(180000);
        $body = '{"id":777,"concurrent":true}';
        return new App\Services\ReadModel\SnapshotRecord(
            entityType: $entityType,
            entityId: $entityId,
            locale: $locale,
            projectionKind: $projectionKind,
            revision: 1,
            status: 'published',
            body: $body,
            etag: App\Services\ReadModel\SnapshotRecord::makeEtag($body),
            contentDigest: App\Services\ReadModel\SnapshotRecord::makeDigest($body),
        );
    }
};

$payload = app(App\Services\ReadModel\ReadModelStore::class)->getPreSerialized('hadith', 777, 'tr', 'detail', $recovery);
echo json_encode(['status' => $payload->status, 'rev' => $payload->revision]);
PHP;

        $procs = [];
        $pipesList = [];

        for ($i = 0; $i < 6; $i++) {
            $spec = [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ];
            $proc = proc_open(['php', '-r', $script], $spec, $pipes, base_path());
            $this->assertIsResource($proc);
            fclose($pipes[0]);
            $procs[] = $proc;
            $pipesList[] = $pipes;
        }

        $statuses = [];
        foreach ($procs as $idx => $proc) {
            $stdout = stream_get_contents($pipesList[$idx][1]);
            $stderr = stream_get_contents($pipesList[$idx][2]);
            fclose($pipesList[$idx][1]);
            fclose($pipesList[$idx][2]);
            $exitCode = proc_close($proc);

            $this->assertSame(0, $exitCode, "Child {$idx} failed: {$stderr}");
            $decoded = json_decode((string) $stdout, true);
            $this->assertIsArray($decoded, "Unexpected output: {$stdout}");
            $statuses[] = $decoded['status'] ?? null;
        }

        $this->assertSame(array_fill(0, 6, ReadModelPayload::STATUS_HIT), $statuses);
        $recoveryCalls = (int) Redis::connection('state')->command('get', [$counterKey]);
        $this->assertSame(1, $recoveryCalls);
        Redis::connection('state')->del([$counterKey]);
    }

    public function test_pipeline_hmget_reads_eight_editions_in_one_round_trip(): void
    {
        $store = app(ReadModelStore::class);
        $keys = [];

        for ($edition = 1; $edition <= 8; $edition++) {
            $key = CacheKey::quranComparisonEdition(1, 'uthmani', $edition, 1);
            $body = json_encode(['surah' => 1, 'edition' => $edition], JSON_THROW_ON_ERROR);
            $store->putPayload($key, $body, SnapshotRecord::makeEtag($body), SnapshotRecord::makeDigest($body), 1);
            $keys[] = $key;
        }

        // Warm script SHA once before measuring warm pipeline round trips.
        $store->pipelineHmget($keys);

        $report = RedisMonitor::measure(fn (): array => $store->pipelineHmget($keys));
        $report->assertMaxRedisRoundTrips(1, 'cache');

        /** @var array<string, ?ReadModelPayload> $results */
        $results = $report->result();
        $this->assertCount(8, $results);
        foreach ($keys as $key) {
            $this->assertNotNull($results[$key]);
            $this->assertTrue($results[$key]->isHit());
        }
    }

    public function test_redis_cache_flush_preserves_queue_and_state_and_circuit_breaker_opens_on_outage(): void
    {
        $store = app(ReadModelStore::class);
        $payloadKey = CacheKey::hadith(505, 'tr', 2);
        $body = '{"id":505,"recovered":true}';

        $store->putPayload($payloadKey, $body, '"etag-505"', 'digest-505', 2);
        $this->assertTrue($store->switchHeadMonotonic('hadith', 505, 'tr', 'detail', 2, 'published', $payloadKey));

        $queueSentinel = 'eh:test:queue_isolation_sentinel';
        Redis::connection('queue')->command('set', [$queueSentinel, 'keep-me']);

        // Flush only redis-cache to simulate eviction/restart.
        Redis::connection('cache')->command('flushdb');

        $this->assertSame('keep-me', Redis::connection('queue')->command('get', [$queueSentinel]));
        Redis::connection('queue')->command('del', [[$queueSentinel]]);

        $durableHead = $store->readDurableHead('hadith', 505, 'tr', 'detail');
        $this->assertSame(2, $durableHead['revision'] ?? null);

        $recovery = new class($body) implements SnapshotRecoveryInterface
        {
            public function __construct(private readonly string $body) {}

            public function findLatest(string $entityType, int $entityId, string $locale, string $projectionKind): SnapshotRecord
            {
                return new SnapshotRecord(
                    entityType: $entityType,
                    entityId: $entityId,
                    locale: $locale,
                    projectionKind: $projectionKind,
                    revision: 2,
                    status: 'published',
                    body: $this->body,
                    etag: '"etag-505"',
                    contentDigest: 'digest-505',
                );
            }
        };

        $recovered = $store->getPreSerialized('hadith', 505, 'tr', 'detail', $recovery);
        $this->assertTrue($recovered->isHit());
        $this->assertSame($body, $recovered->body);

        // Simulate real Redis outage & circuit breaker trip.
        $origHost = config('database.redis.cache.host');
        $origPort = config('database.redis.cache.port');
        $origPersistent = config('database.redis.options.persistent');
        config([
            'database.redis.options.persistent' => false,
            'database.redis.cache.host' => '127.0.0.1',
            'database.redis.cache.port' => 63999,
            'database.redis.cache.max_retries' => 0,
            'read_models.circuit_breaker.failure_threshold' => 2,
        ]);
        app()->forgetInstance('redis');
        Redis::clearResolvedInstances();
        $breaker = app(RedisCircuitBreaker::class);
        $breaker->reset();

        try {
            for ($attempt = 0; $attempt < 2; $attempt++) {
                try {
                    $store->atomicReadFull('hadith', 505, 'tr', 'detail');
                    $this->fail('Expected CacheBackendUnavailableException on dead Redis socket.');
                } catch (CacheBackendUnavailableException) {
                    // Expected
                }
            }

            $this->assertTrue($breaker->isOpen('cache'));

            $this->expectException(CacheBackendUnavailableException::class);
            $store->atomicReadFull('hadith', 505, 'tr', 'detail');
        } finally {
            config([
                'database.redis.options.persistent' => $origPersistent,
                'database.redis.cache.host' => $origHost,
                'database.redis.cache.port' => $origPort,
                'database.redis.cache.max_retries' => 3,
                'read_models.circuit_breaker.failure_threshold' => 5,
            ]);
            app()->forgetInstance('redis');
            Redis::clearResolvedInstances();
            $breaker->reset();
        }
    }

    public function test_application_code_never_calls_forbidden_redis_commands(): void
    {
        $paths = [app_path(), base_path('routes'), base_path('config')];
        $forbiddenPattern = '/\b(?:flushall|FLUSHALL)\b|->keys\s*\(|command\(\s*[\'"]keys[\'"]/';

        foreach ($paths as $dir) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir));
            foreach ($iterator as $file) {
                if (! $file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                    continue;
                }

                $content = file_get_contents($file->getPathname());
                $this->assertIsString($content);
                $this->assertDoesNotMatchRegularExpression(
                    $forbiddenPattern,
                    $content,
                    'Forbidden Redis command found in '.$file->getPathname()
                );
            }
        }

        // Guard against unused DB query on simple check.
        $this->assertGreaterThanOrEqual(0, DB::connection('pgsql')->selectOne('SELECT 1 AS ok')->ok);
    }
}
