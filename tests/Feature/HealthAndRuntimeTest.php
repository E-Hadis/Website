<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class HealthAndRuntimeTest extends TestCase
{
    public function test_live_endpoint_returns_200_with_zero_sql_and_no_cookies(): void
    {
        DB::connection('pgsql')->flushQueryLog();
        DB::connection('pgsql')->enableQueryLog();
        DB::connection('pgsql_direct')->flushQueryLog();
        DB::connection('pgsql_direct')->enableQueryLog();

        $response = $this->get('/_health/live');

        $response
            ->assertStatus(200)
            ->assertJson([
                'status' => 'ok',
                'service' => 'e-hadis',
            ]);

        $cacheControl = (string) $response->headers->get('Cache-Control');
        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertStringContainsString('private', $cacheControl);

        $this->assertEmpty($response->headers->getCookies());
        $this->assertCount(0, DB::connection('pgsql')->getQueryLog());
        $this->assertCount(0, DB::connection('pgsql_direct')->getQueryLog());
    }

    public function test_ready_endpoint_verifies_all_real_backing_services(): void
    {
        $response = $this->get('/_health/ready');

        $response
            ->assertStatus(200)
            ->assertJsonPath('status', 'ready')
            ->assertJsonPath('checks.pgsql.ok', true)
            ->assertJsonPath('checks.pgsql_direct.ok', true)
            ->assertJsonPath('checks.redis_cache.ok', true)
            ->assertJsonPath('checks.redis_queue.ok', true)
            ->assertJsonPath('checks.redis_state.ok', true)
            ->assertJsonPath('checks.typesense.ok', true)
            ->assertJsonPath('checks.shared_storage.ok', true);
    }

    public function test_forbidden_api_v1_namespace_returns_404(): void
    {
        $this->get('/api/v1/health/live')->assertStatus(404);
    }

    public function test_runtime_is_not_using_sqlite_or_array_or_minio(): void
    {
        $this->assertSame('pgsql', config('database.default'));
        $this->assertSame('redis', config('cache.default'));
        $this->assertSame('redis', config('queue.default'));
        $this->assertSame('shared', config('filesystems.default'));
        $this->assertSame(storage_path('app/shared'), config('filesystems.disks.shared.root'));
        $this->assertEmpty(config('filesystems.disks.s3.endpoint'));
    }

    public function test_pgbouncer_handles_100_consecutive_parameterized_prepared_queries(): void
    {
        $conn = DB::connection('pgsql');

        for ($i = 1; $i <= 100; $i++) {
            $row = $conn->selectOne('SELECT ?::int AS n, ?::text AS label', [$i, "item-{$i}"]);
            $this->assertNotNull($row);
            $this->assertSame($i, (int) $row->n);
            $this->assertSame("item-{$i}", $row->label);
        }

        $directRow = DB::connection('pgsql_direct')->selectOne('SELECT ?::int AS n', [42]);
        $this->assertNotNull($directRow);
        $this->assertSame(42, (int) $directRow->n);
    }

    public function test_redis_instances_enforce_expected_eviction_policies(): void
    {
        $cachePolicy = Redis::connection('cache')->client()->config('GET', 'maxmemory-policy');
        $queuePolicy = Redis::connection('queue')->client()->config('GET', 'maxmemory-policy');
        $statePolicy = Redis::connection('state')->client()->config('GET', 'maxmemory-policy');

        $this->assertSame('allkeys-lfu', $cachePolicy['maxmemory-policy'] ?? null);
        $this->assertSame('noeviction', $queuePolicy['maxmemory-policy'] ?? null);
        $this->assertSame('noeviction', $statePolicy['maxmemory-policy'] ?? null);
    }

    public function test_shared_storage_disk_reads_and_writes(): void
    {
        $disk = Storage::disk('shared');
        $probe = '.runtime-probe-'.uniqid('', true);

        $this->assertTrue($disk->put($probe, 'ehadis-ok'));
        $this->assertSame('ehadis-ok', $disk->get($probe));
        $this->assertTrue($disk->delete($probe));
    }
}
