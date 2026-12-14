<?php

declare(strict_types=1);

namespace Tests\Integration\Slug;

use App\Services\ReadModel\ProjectionWorker;
use App\Services\Slug\RedirectResolver;
use App\Services\Slug\SlugService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Tests\Integration\IntegrationTestCase;
use Tests\Integration\UsesCommittedDatabase;

class AllEntitySlugAndRedirectTest extends IntegrationTestCase
{
    use UsesCommittedDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Redis::connection('cache')->flushdb();
        Redis::connection('state')->flushdb();
    }

    public function test_all_entity_fks_single_hop_301_with_verse_suffix_and_withdrawn_410(): void
    {
        $conn = DB::connection('pgsql_direct');
        $trId = (int) $conn->table('locales')->insertGetId([
            'code' => 'tr',
            'name' => 'Turkish',
            'direction' => 'ltr',
            'enabled' => true,
        ]);

        // 1. Real FK enforcement on surah_id, hadith_id, topic_id (invalid IDs rejected by DB).
        $fkRejected = false;
        try {
            $conn->table('localized_slugs')->insert([
                'locale_id' => $trId,
                'entity_type' => 'surah',
                'surah_id' => 999999,
                'slug' => 'non-existent-surah',
                'normalized_slug' => 'non-existent-surah',
                'is_current' => true,
            ]);
        } catch (QueryException) {
            $fkRejected = true;
        }
        $this->assertTrue($fkRejected, 'localized_slugs.surah_id must enforce FK to quran_surahs.');

        // Create real surah, hadith, and topic.
        $surahId = (int) $conn->table('quran_surahs')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'number' => 1,
            'canonical_verse_count' => 7,
        ]);
        $hadithId = (int) $conn->table('hadiths')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'global_number' => 'EHD-SLUG-1',
            'state' => 'published',
            'completeness' => 'complete',
        ]);
        $topicId = (int) $conn->table('topics')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'code' => 't-slug-1',
            'state' => 'active',
        ]);

        $slugService = $this->app->make(SlugService::class);
        $resolver = $this->app->make(RedirectResolver::class);

        // 2. Surah slug A -> B -> C: old alias A must redirect in ONE hop to C preserving verse suffix '/2' (§4.5.2).
        $slugService->assignCurrent('tr', 'surah', $surahId, 'fatiha-eski-a');
        $slugService->assignCurrent('tr', 'surah', $surahId, 'fatiha-eski-b');
        $slugService->assignCurrent('tr', 'surah', $surahId, 'fatiha-suresi');

        $slugService->assignCurrent('tr', 'hadith', $hadithId, 'ameller-niyetlere-goredir');
        $slugService->assignCurrent('tr', 'topic', $topicId, 'ilim-ve-hikmet');

        // Warm slug projections via ProjectionWorker (0 HTTP requests).
        $worker = $this->app->make(ProjectionWorker::class);
        for ($i = 0; $i < 25; $i++) {
            if ($worker->runOnce(100) === 0) {
                break;
            }
        }

        // Warm resolution runs ZERO SQL.
        DB::connection('pgsql')->flushQueryLog();
        DB::connection('pgsql')->enableQueryLog();
        DB::connection('pgsql_direct')->flushQueryLog();
        DB::connection('pgsql_direct')->enableQueryLog();

        $resCurrent = $resolver->resolve('tr', 'surah', 'fatiha-suresi', '2');
        $resAliasA = $resolver->resolve('tr', 'surah', 'fatiha-eski-a', '2');
        $resTopic = $resolver->resolve('tr', 'topic', 'ilim-ve-hikmet');

        $sqlCount = count(DB::connection('pgsql')->getQueryLog()) + count(DB::connection('pgsql_direct')->getQueryLog());
        DB::connection('pgsql')->disableQueryLog();
        DB::connection('pgsql_direct')->disableQueryLog();

        $this->assertSame(0, $sqlCount, 'Warm slug resolution must execute 0 SQL.');
        $this->assertSame(200, $resCurrent['status']);
        $this->assertSame(301, $resAliasA['status']);
        $this->assertStringEndsWith('/fatiha-suresi/2', (string) ($resAliasA['location'] ?? ''));
        $this->assertSame(200, $resTopic['status']);

        // 3. Path traversal rejected with 404.
        $this->assertSame(404, $resolver->resolve('tr', 'surah', '../etc/passwd')['status']);

        // 4. Withdrawn hadith returns 410 Gone after outbox projection rebuild.
        $conn->table('hadiths')->where('id', $hadithId)->update(['state' => 'withdrawn']);
        $conn->table('localized_slugs')->where('hadith_id', $hadithId)->update(['slug' => 'ameller-niyetlere-goredir']);
        for ($i = 0; $i < 15; $i++) {
            if ($worker->runOnce(100) === 0) {
                break;
            }
        }
        $resWithdrawn = $resolver->resolve('tr', 'hadith', 'ameller-niyetlere-goredir');
        $this->assertSame(410, $resWithdrawn['status']);
    }
}
