<?php

declare(strict_types=1);

namespace Tests\Integration\Recovery;

use App\Services\Import\Quran\QuranCoreImporter;
use App\Services\ReadModel\PreloadService;
use App\Services\ReadModel\ProjectionWorker;
use App\Services\ReadModel\ReadModelStore;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Tests\Integration\IntegrationTestCase;
use Tests\Integration\UsesCommittedDatabase;

class Phase4RecoveryTest extends IntegrationTestCase
{
    use UsesCommittedDatabase;

    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();
        Redis::connection('cache')->flushdb();
        Redis::connection('state')->flushdb();

        $this->tempDir = sys_get_temp_dir().'/ehadis-p4-rec-'.bin2hex(random_bytes(4));
        mkdir($this->tempDir, 0777, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tempDir)) {
            foreach (glob($this->tempDir.'/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($this->tempDir);
        }

        parent::tearDown();
    }

    public function test_full_redis_loss_recovery_preload_revision_fencing_and_outbox_backlog_drain(): void
    {
        // 1. Seed canonical surah + hadith and warm Redis via ProjectionWorker.
        $quranPath = $this->tempDir.'/fatiha.json';
        file_put_contents($quranPath, json_encode([
            'surahs' => [[
                'number' => 1,
                'canonical_verse_count' => 1,
                'revelation_type' => 'meccan',
                'name_ar' => 'الفاتحة',
                'verses' => [['number' => 1, 'exact_text' => 'بِسْمِ اللَّهِ الرَّحْمَٰنِ الرَّحِيمِ']],
            ]],
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        $this->app->make(QuranCoreImporter::class)->importFromJsonFile($quranPath);
        $conn = DB::connection('pgsql_direct');
        $surahId = (int) $conn->table('quran_surahs')->where('number', 1)->value('id');
        $hadithId = (int) $conn->table('hadiths')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'global_number' => 'EHD-REC-1',
            'state' => 'published',
            'completeness' => 'complete',
        ]);

        // Generate 25 rapid back-to-back updates on the same hadith (backlog + coalescing test).
        for ($i = 1; $i <= 25; $i++) {
            $conn->table('hadiths')->where('id', $hadithId)->update(['completeness' => $i % 2 === 0 ? 'partial' : 'complete']);
        }

        $worker = $this->app->make(ProjectionWorker::class);
        for ($i = 0; $i < 30; $i++) {
            if ($worker->runOnce(200) === 0) {
                break;
            }
        }
        $this->assertSame(0, $conn->table('outbox_events')->whereNull('processed_at')->count());

        $store = $this->app->make(ReadModelStore::class);
        $this->assertSame('HIT', $store->atomicReadFull('quran_surah', $surahId, 'global', 'detail')->status);
        $this->assertSame('HIT', $store->atomicReadFull('hadith', $hadithId, 'global', 'detail')->status);

        // 2. Simulate TOTAL Redis loss (both cache AND state flushed).
        Redis::connection('cache')->flushdb();
        Redis::connection('state')->flushdb();
        $this->assertSame('MISS', $store->atomicReadFull('quran_surah', $surahId, 'global', 'detail')->status);

        // 3. Critical preload recovers surah from read_model_snapshots (ZERO canonical joins), then reconcile recovers remaining heads.
        $preloadSummary = $this->app->make(PreloadService::class)->warmTier('critical', 100);
        $this->assertGreaterThanOrEqual(1, $preloadSummary['warmed']);

        $exit = Artisan::call('ehadis:reconcile');
        $this->assertSame(0, $exit);

        // 4. Warm reads after recovery execute ZERO SQL.
        DB::connection('pgsql')->flushQueryLog();
        DB::connection('pgsql')->enableQueryLog();
        $surahAfter = $store->atomicReadFull('quran_surah', $surahId, 'global', 'detail');
        $hadithAfter = $store->atomicReadFull('hadith', $hadithId, 'global', 'detail');
        $sqlCount = count(DB::connection('pgsql')->getQueryLog());
        DB::connection('pgsql')->disableQueryLog();

        $this->assertSame(0, $sqlCount);
        $this->assertSame('HIT', $surahAfter->status);
        $this->assertSame('HIT', $hadithAfter->status);

        // 5. Out-of-order revision fencing: writing rev=10 then attempting rev=9 MUST NOT downgrade head (§6.4.1).
        $switched10 = $store->switchHeadMonotonic('hadith', $hadithId, 'global', 'detail', 10, 'published', 'eh:rm:v1:hadith:'.$hadithId.':global:10');
        $this->assertTrue($switched10);
        $downgrade9 = $store->switchHeadMonotonic('hadith', $hadithId, 'global', 'detail', 9, 'published', 'eh:rm:v1:hadith:'.$hadithId.':global:9');
        $this->assertFalse($downgrade9);
    }
}
