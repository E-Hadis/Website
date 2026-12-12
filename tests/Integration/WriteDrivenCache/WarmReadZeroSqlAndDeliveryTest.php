<?php

declare(strict_types=1);

namespace Tests\Integration\WriteDrivenCache;

use App\Models\Work;
use App\Services\ReadModel\CacheKey;
use App\Services\ReadModel\ProjectionMetrics;
use App\Services\ReadModel\ReadModelStore;
use App\Services\ReadModel\RedisCircuitBreaker;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Tests\Integration\IntegrationTestCase;
use Tests\Integration\UsesCommittedDatabase;
use Tests\Support\QueryCounter;
use Tests\Support\RedisMonitor;

final class WarmReadZeroSqlAndDeliveryTest extends IntegrationTestCase
{
    use UsesCommittedDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resetCommittedDatabase();

        app(RedisCircuitBreaker::class)->reset();
        app(ProjectionMetrics::class)->reset();
        Redis::connection('cache')->command('flushdb');
        Redis::connection('state')->command('del', [[
            CacheKey::head('work', 1, 'global', 'detail'),
            CacheKey::head('work', 2, 'global', 'detail'),
            CacheKey::head('work', 3, 'global', 'detail'),
        ]]);
    }

    public function test_warm_http_delivery_304_no_body_etag_isolation_and_draft_leak_prevention(): void
    {
        $workA = Work::query()->create([
            'public_id' => (string) Str::uuid(),
            'original_title' => 'Al-Adab al-Mufrad',
            'publication_state' => 'published',
        ]);
        $workB = Work::query()->create([
            'public_id' => (string) Str::uuid(),
            'original_title' => 'Shamail al-Muhammadiyya',
            'publication_state' => 'published',
        ]);
        $draftWork = Work::query()->create([
            'public_id' => (string) Str::uuid(),
            'original_title' => 'Hidden Draft Treatise',
            'publication_state' => 'draft',
        ]);

        Artisan::call('ehadis:projection:work', ['--once' => true]);

        $store = app(ReadModelStore::class);
        $this->assertTrue($store->atomicReadFull('work', $draftWork->id, 'global', 'detail')->isMiss());

        // Warm Lua scripts once before measuring warm path.
        $store->atomicReadEtag('work', $workA->id, 'global', 'detail');
        $store->atomicReadFull('work', $workA->id, 'global', 'detail');

        $etagAInitial = (string) $this->get('/_test/delivery/cached/'.$workA->id)->headers->get('ETag');
        $etagBInitial = (string) $this->get('/_test/delivery/cached/'.$workB->id)->headers->get('ETag');
        $this->assertNotEmpty($etagAInitial);
        $this->assertNotEmpty($etagBInitial);

        // Warm 200 and 304 HTTP paths run ZERO SQL and <= 1 Redis round-trip.
        $queries = QueryCounter::measure(function () use ($workA, $etagAInitial): void {
            $resp200 = $this->get('/_test/delivery/cached/'.$workA->id);
            $resp200->assertStatus(200);
            $resp200->assertHeader('X-Delivery-Mode', 'cached_bytes');
            $this->assertStringContainsString('Al-Adab al-Mufrad', (string) $resp200->getContent());

            $redis304 = RedisMonitor::measure(fn () => $this->get('/_test/delivery/cached/'.$workA->id, [
                'If-None-Match' => $etagAInitial,
            ]));
            $resp304 = $redis304->result();
            $resp304->assertStatus(304);
            $resp304->assertHeader('X-Delivery-Mode', 'no_body');
            $this->assertSame('', $resp304->getContent());
            $redis304->assertMaxRedisRoundTrips(1, 'cache');
        });
        $queries->assertZeroSql();

        // Update ONLY workB -> workB's ETag MUST change while workA's ETag MUST stay identical!
        $workB->update(['original_title' => 'Shamail al-Muhammadiyya Revised']);
        Artisan::call('ehadis:projection:work', ['--once' => true]);

        $etagAAfter = (string) $this->get('/_test/delivery/cached/'.$workA->id)->headers->get('ETag');
        $etagBAfter = (string) $this->get('/_test/delivery/cached/'.$workB->id)->headers->get('ETag');

        $this->assertSame($etagAInitial, $etagAAfter, 'Updating unrelated Work B must not mutate Work A ETag.');
        $this->assertNotSame($etagBInitial, $etagBAfter, 'Updating Work B must rotate Work B ETag.');

        // Withdrawing Work A returns 404 via cached_bytes and blocks stale payload leakage.
        $workA->update(['publication_state' => 'withdrawn']);
        Artisan::call('ehadis:projection:work', ['--once' => true]);

        $withdrawnResp = $this->get('/_test/delivery/cached/'.$workA->id);
        $withdrawnResp->assertStatus(404);
    }
}
