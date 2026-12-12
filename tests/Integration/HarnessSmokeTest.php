<?php

declare(strict_types=1);

namespace Tests\Integration;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\AssertionFailedError;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Process\Process;
use Tests\Fixtures\FixtureFactory;
use Tests\Support\QueryCounter;
use Tests\Support\RedisMonitor;
use Tests\Support\TypesenseSpy;

class HarnessSmokeTest extends IntegrationTestCase
{
    use UsesCommittedDatabase;

    public function test_real_backing_services_handshakes_and_versions(): void
    {
        $pgVersion = (string) (DB::connection('pgsql_direct')->selectOne('SELECT version() AS v')->v ?? '');
        $this->assertStringContainsString('PostgreSQL 16', $pgVersion);

        $cacheKey = $this->scopedCacheKey('smoke');
        $stateKey = $this->scopedStateKey('head');

        Redis::connection('cache')->set($cacheKey, 'ok', 'EX', 30);
        $this->assertSame('ok', Redis::connection('cache')->get($cacheKey));

        Redis::connection('state')->set($stateKey, 'v1', 'EX', 30);
        $this->assertSame('v1', Redis::connection('state')->get($stateKey));

        $queuePong = Redis::connection('queue')->ping();
        $this->assertTrue($queuePong === true || str_contains((string) $queuePong, 'PONG'));

        $ts = TypesenseSpy::makeClient();
        $this->assertSame(['ok' => true], $ts->health->retrieve());

        $disk = Storage::disk('shared');
        $probe = '.harness-smoke-'.FixtureFactory::uniqueSlug('probe');
        $this->assertTrue($disk->put($probe, 'ok'));
        $this->assertSame('ok', $disk->get($probe));
        $this->assertTrue($disk->delete($probe));
    }

    public function test_get_with_counters_verifies_zero_sql_zero_typesense_and_zero_redis_on_live_probe(): void
    {
        $measured = $this->getWithCounters('/_health/live');

        $measured->response->assertStatus(200);
        $measured->sql->assertZeroSql();
        $measured->typesense->assertZeroTypesenseCalls();
        $measured->redis->assertMaxRedisRoundTrips(0);
    }

    public function test_query_counter_passes_on_zero_sql_and_fails_with_sql_dump_on_query(): void
    {
        $clean = QueryCounter::measure(static fn (): int => 123);
        $clean->assertZeroSql();
        $this->assertSame(123, $clean->result());

        $withSql = QueryCounter::measure(static fn (): mixed => DB::connection('pgsql')->selectOne('SELECT 1 AS n'));
        $this->assertSame(1, $withSql->count());

        $failed = false;
        try {
            $withSql->assertZeroSql();
        } catch (AssertionFailedError $e) {
            $failed = true;
            $this->assertStringContainsString('SELECT 1 AS n', $e->getMessage());
            $this->assertStringContainsString('[pgsql]', $e->getMessage());
        }

        $this->assertTrue($failed, 'QueryCounter::assertZeroSql() must fail when SQL executes.');
    }

    public function test_redis_monitor_and_typesense_spy_count_real_calls_without_mocking(): void
    {
        $key = $this->scopedCacheKey('monitor');

        $redisReport = RedisMonitor::measure(function () use ($key): void {
            Redis::connection('cache')->set($key, 'hello', 'EX', 30);
            Redis::connection('cache')->get($key);
        });

        $this->assertGreaterThanOrEqual(2, $redisReport->totalCalls('cache'));
        $redisReport->assertMaxRedisRoundTrips(2, 'cache');

        $zeroTypesense = TypesenseSpy::measure(static fn (): string => 'no-op');
        $zeroTypesense->assertZeroTypesenseCalls();

        $tsClient = TypesenseSpy::makeClient();
        $realTypesense = TypesenseSpy::measure(static fn (): array => $tsClient->health->retrieve());
        $this->assertSame(['ok' => true], $realTypesense->result());
        $realTypesense->assertCount(1);
    }

    public function test_container_guard_rejects_sqlite_and_array_cache_in_isolated_subprocess(): void
    {
        $bootstrapScript = <<<'PHP'
require __DIR__ . '/vendor/autoload.php';
$app = require __DIR__ . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
Tests\Support\ContainerGuard::assertRealServicesConfigured();
PHP;

        $sqliteProcess = new Process(['php', '-r', $bootstrapScript], base_path(), [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => ':memory:',
            'CACHE_STORE' => 'redis',
            'QUEUE_CONNECTION' => 'redis',
            'SESSION_DRIVER' => 'redis',
        ]);
        $sqliteProcess->run();
        $this->assertNotSame(0, $sqliteProcess->getExitCode());
        $this->assertStringContainsString('SQLite/in-memory', $sqliteProcess->getErrorOutput().$sqliteProcess->getOutput());

        $arrayCacheProcess = new Process(['php', '-r', $bootstrapScript], base_path(), [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'pgsql',
            'CACHE_STORE' => 'array',
            'QUEUE_CONNECTION' => 'redis',
            'SESSION_DRIVER' => 'redis',
        ]);
        $arrayCacheProcess->run();
        $this->assertNotSame(0, $arrayCacheProcess->getExitCode());
        $this->assertStringContainsString('In-memory/file cache', $arrayCacheProcess->getErrorOutput().$arrayCacheProcess->getOutput());
    }

    public function test_uses_committed_database_exposes_commits_across_connections_and_resets_cleanly(): void
    {
        $table = '_harness_commit_probe';
        $direct = DB::connection('pgsql_direct');
        $direct->statement("CREATE TABLE IF NOT EXISTS {$table} (id BIGSERIAL PRIMARY KEY, label TEXT NOT NULL)");

        try {
            $direct->beginTransaction();
            $direct->insert("INSERT INTO {$table} (label) VALUES (?)", ['committed-row']);
            $direct->commit();

            // Must be visible immediately on a separate pooled connection (pgsql via PgBouncer).
            $row = DB::connection('pgsql')->selectOne("SELECT label FROM {$table} WHERE label = ?", ['committed-row']);
            $this->assertNotNull($row);
            $this->assertSame('committed-row', $row->label);

            $this->resetCommittedDatabase();

            $afterReset = DB::connection('pgsql')->selectOne("SELECT COUNT(*) AS cnt FROM {$table}");
            $this->assertSame(0, (int) ($afterReset->cnt ?? -1));
        } finally {
            $direct->statement("DROP TABLE IF EXISTS {$table}");
        }
    }

    public function test_read_stream_chunks_captures_progressive_chunks_with_timestamps(): void
    {
        $response = new StreamedResponse(function (): void {
            echo "chunk-1\n";
            flush();
            echo "chunk-2\n";
            flush();
            echo "chunk-3\n";
            flush();
        });

        $chunks = $this->readStreamChunks($response);

        $this->assertCount(3, $chunks);
        $this->assertSame("chunk-1\n", $chunks[0]['chunk']);
        $this->assertSame("chunk-2\n", $chunks[1]['chunk']);
        $this->assertSame("chunk-3\n", $chunks[2]['chunk']);
        $this->assertGreaterThanOrEqual($chunks[0]['elapsed_ms'], $chunks[2]['elapsed_ms']);
    }
}
