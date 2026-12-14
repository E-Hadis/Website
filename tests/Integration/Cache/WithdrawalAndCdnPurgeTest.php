<?php

declare(strict_types=1);

namespace Tests\Integration\Cache;

use App\Services\Cache\CdnPurger;
use App\Services\Content\WithdrawalService;
use App\Services\ReadModel\ProjectionWorker;
use App\Services\ReadModel\ReadModelStore;
use App\Services\Slug\RedirectResolver;
use App\Services\Slug\SlugService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Tests\Integration\IntegrationTestCase;
use Tests\Integration\UsesCommittedDatabase;

class WithdrawalAndCdnPurgeTest extends IntegrationTestCase
{
    use UsesCommittedDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Redis::connection('cache')->flushdb();
        Redis::connection('state')->flushdb();
    }

    public function test_withdrawal_tombstones_redis_blocks_stale_fallback_returns_410_audits_and_purges_cdn(): void
    {
        $conn = DB::connection('pgsql_direct');
        $conn->table('locales')->insert([
            'code' => 'tr',
            'name' => 'Turkish',
            'direction' => 'ltr',
            'enabled' => true,
        ]);

        $hadithId = (int) $conn->table('hadiths')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'global_number' => 'EHD-WDR-1',
            'state' => 'published',
            'completeness' => 'complete',
        ]);

        $slugService = $this->app->make(SlugService::class);
        $slugService->assignCurrent('tr', 'hadith', $hadithId, 'ornek-hadis-eski');
        $slugService->assignCurrent('tr', 'hadith', $hadithId, 'ornek-hadis-guncel');

        $worker = $this->app->make(ProjectionWorker::class);
        for ($i = 0; $i < 20; $i++) {
            if ($worker->runOnce(100) === 0) {
                break;
            }
        }

        $store = $this->app->make(ReadModelStore::class);
        $resolver = $this->app->make(RedirectResolver::class);

        $this->assertSame('HIT', $store->atomicReadFull('hadith', $hadithId, 'global', 'detail')->status);
        $this->assertSame(200, $resolver->resolve('tr', 'hadith', 'ornek-hadis-guncel')['status']);
        $this->assertSame(301, $resolver->resolve('tr', 'hadith', 'ornek-hadis-eski')['status']);

        // Withdraw hadith -> DB state='withdrawn' + audit_events + CDN purge + Redis tombstone.
        $purger = $this->app->make(CdnPurger::class);
        $this->app->instance(CdnPurger::class, $purger);
        $withdrawal = $this->app->make(WithdrawalService::class);

        $res = $withdrawal->withdraw('hadith', $hadithId, 'copyright_claim');
        $this->assertSame('withdrawn', $res['state']);
        $this->assertTrue($res['cdn_ok']);
        $this->assertCount(2, $res['purged_urls']);
        $this->assertCount(1, $purger->history());

        // Audit record exists and is immutable.
        $this->assertSame(1, $conn->table('audit_events')->where('action', 'content.withdrawn')->where('target_id', $hadithId)->count());

        // Drain outbox -> Redis head becomes TOMBSTONE (zero stale fallback!).
        for ($i = 0; $i < 20; $i++) {
            if ($worker->runOnce(100) === 0) {
                break;
            }
        }

        $this->assertSame('TOMBSTONE', $store->atomicReadFull('hadith', $hadithId, 'global', 'detail')->status);
        // Both current slug AND old alias return 410 Gone.
        $this->assertSame(410, $resolver->resolve('tr', 'hadith', 'ornek-hadis-guncel')['status']);
        $this->assertSame(410, $resolver->resolve('tr', 'hadith', 'ornek-hadis-eski')['status']);

        // Authorized restore brings entity back to HIT & 200 OK.
        $withdrawal->restore('hadith', $hadithId, 'claim_resolved');
        for ($i = 0; $i < 20; $i++) {
            if ($worker->runOnce(100) === 0) {
                break;
            }
        }

        $this->assertSame('HIT', $store->atomicReadFull('hadith', $hadithId, 'global', 'detail')->status);
        $this->assertSame(200, $resolver->resolve('tr', 'hadith', 'ornek-hadis-guncel')['status']);
    }
}
