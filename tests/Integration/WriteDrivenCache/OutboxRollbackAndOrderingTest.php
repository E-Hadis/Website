<?php

declare(strict_types=1);

namespace Tests\Integration\WriteDrivenCache;

use App\Models\Person;
use App\Services\ReadModel\CacheKey;
use App\Services\ReadModel\ProjectionMetrics;
use App\Services\ReadModel\ReadModelStore;
use App\Services\ReadModel\RedisCircuitBreaker;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Tests\Integration\IntegrationTestCase;
use Tests\Integration\UsesCommittedDatabase;

final class OutboxRollbackAndOrderingTest extends IntegrationTestCase
{
    use UsesCommittedDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resetCommittedDatabase();

        app(RedisCircuitBreaker::class)->reset();
        app(ProjectionMetrics::class)->reset();
        Redis::connection('cache')->command('flushdb');

        $stateKeys = [];
        for ($i = 1; $i <= 10; $i++) {
            $stateKeys[] = CacheKey::head('person', $i, 'global', 'detail');
        }
        Redis::connection('state')->command('del', [$stateKeys]);
    }

    public function test_transaction_rollback_produces_zero_outbox_snapshots_or_redis_writes(): void
    {
        $conn = DB::connection('pgsql');
        $conn->beginTransaction();
        $conn->table('persons')->insert([
            'public_id' => (string) Str::uuid(),
            'display_name_fallback' => 'Should Roll Back',
            'identity_state' => 'verified',
        ]);
        $conn->rollBack();

        $this->assertSame(0, DB::table('outbox_events')->count());
        Artisan::call('ehadis:projection:work', ['--once' => true]);

        $this->assertSame(0, DB::table('read_model_snapshots')->count());
        $this->assertSame(0, DB::table('read_model_heads')->count());
        $this->assertTrue(app(ReadModelStore::class)->atomicReadFull('person', 1, 'global', 'detail')->isMiss());
    }

    public function test_duplicate_replays_and_out_of_order_revisions_never_downgrade_head(): void
    {
        $person = Person::query()->create([
            'public_id' => (string) Str::uuid(),
            'display_name_fallback' => 'Ordering Scholar V1',
            'identity_state' => 'verified',
        ]);

        Artisan::call('ehadis:projection:work', ['--once' => true]);

        // Update to V2 and run worker cleanly -> rev 2
        $person->update(['display_name_fallback' => 'Ordering Scholar V2']);
        Artisan::call('ehadis:projection:work', ['--once' => true]);

        $store = app(ReadModelStore::class);
        $v2 = $store->atomicReadFull('person', $person->id, 'global', 'detail');
        $this->assertTrue($v2->isHit());
        $this->assertSame(2, $v2->revision);

        // Replay duplicate V2 without data change -> revision remains 2 (no redundant snapshot)
        DB::connection('pgsql')->table('persons')->where('id', $person->id)->update(['updated_at' => now()]);
        Artisan::call('ehadis:projection:work', ['--once' => true]);

        $headRev = (int) DB::table('read_model_heads')
            ->where('entity_type', 'person')
            ->where('entity_id', $person->id)
            ->where('projection_kind', 'detail')
            ->value('published_revision');
        $this->assertSame(2, $headRev);

        // Out-of-order late stale head switch (rev 1 arriving after rev 2) must be rejected by both state and cache Lua scripts.
        $staleKey = CacheKey::person($person->id, 'global', 1);
        $this->assertFalse($store->switchHeadMonotonic('person', $person->id, 'global', 'detail', 1, 'published', $staleKey));
        $this->assertFalse($store->repairCacheHead('person', $person->id, 'global', 'detail', 1, 'published', $staleKey));

        $stillV2 = $store->atomicReadFull('person', $person->id, 'global', 'detail');
        $this->assertSame(2, $stillV2->revision);
        $this->assertStringContainsString('Ordering Scholar V2', $stillV2->body);
    }

    public function test_pending_events_survive_worker_restart_and_drain_on_next_process(): void
    {
        $person = Person::query()->create([
            'public_id' => (string) Str::uuid(),
            'display_name_fallback' => 'Restart Resilient Scholar',
            'identity_state' => 'verified',
        ]);

        $this->assertGreaterThan(0, DB::table('outbox_events')->whereNull('processed_at')->count());

        // Separate OS worker process starts up and drains all pending events.
        $proc = proc_open(
            ['php', 'artisan', 'ehadis:projection:work', '--once'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            base_path()
        );
        $this->assertIsResource($proc);
        fclose($pipes[0]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        $this->assertSame(0, $code, (string) $err);

        $hit = app(ReadModelStore::class)->atomicReadFull('person', $person->id, 'global', 'detail');
        $this->assertTrue($hit->isHit());
        $this->assertStringContainsString('Restart Resilient Scholar', $hit->body);
    }
}
