<?php

declare(strict_types=1);

namespace Tests\Integration\WriteDrivenCache;

use App\Models\License;
use App\Models\Locale;
use App\Models\Person;
use App\Models\Work;
use App\Services\ReadModel\CacheKey;
use App\Services\ReadModel\ProjectionMetrics;
use App\Services\ReadModel\ReadModelStore;
use App\Services\ReadModel\RedisCircuitBreaker;
use App\Services\Slug\RouteDictionary;
use App\Services\Slug\SlugResolution;
use App\Services\Slug\SlugResolver;
use Database\Seeders\LicenseSeeder;
use Database\Seeders\LocaleSeeder;
use Database\Seeders\LocalizedRouteSegmentSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use PDO;
use Tests\Integration\IntegrationTestCase;
use Tests\Integration\UsesCommittedDatabase;
use Tests\Support\QueryCounter;

final class NoReaderAutoWarmTest extends IntegrationTestCase
{
    use UsesCommittedDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resetCommittedDatabase();

        app(RedisCircuitBreaker::class)->reset();
        app(ProjectionMetrics::class)->reset();
        Redis::connection('cache')->command('flushdb');

        $stateKeys = [
            CacheKey::head('dict', 1, 'global', 'locales'),
            CacheKey::head('dict', 2, 'global', 'licenses'),
            CacheKey::head('dict', RouteDictionary::ENTITY_ID_ROUTE_SEGMENTS, 'global', 'route_segments'),
        ];
        for ($i = 1; $i <= 60; $i++) {
            $stateKeys[] = CacheKey::head('person', $i, 'global', 'detail');
            $stateKeys[] = CacheKey::head('work', $i, 'global', 'detail');
            $stateKeys[] = CacheKey::head('data_source', $i, 'global', 'detail');
            $stateKeys[] = CacheKey::head('slug', $i, 'tr', 'surah');
        }
        Redis::connection('state')->command('del', [$stateKeys]);
    }

    public function test_all_five_canonical_write_paths_auto_warm_redis_without_http_or_manual_warm(): void
    {
        $start = microtime(true);

        // 1) Seeder write path
        (new LocaleSeeder)->run();
        (new LicenseSeeder)->run();
        (new LocalizedRouteSegmentSeeder)->run();

        $trId = (int) Locale::query()->where('code', 'tr')->value('id');
        $ccById = (int) License::query()->where('code', 'CC-BY-4.0')->value('id');

        // 2) Eloquent write path
        $person = Person::query()->create([
            'public_id' => (string) Str::uuid(),
            'display_name_fallback' => 'AutoWarm Eloquent Person',
            'identity_state' => 'verified',
        ]);

        // 3) Query Builder upsert write path
        $workPub = (string) Str::uuid();
        DB::connection('pgsql')->table('works')->upsert([
            [
                'public_id' => $workPub,
                'original_title' => 'AutoWarm Upsert Work',
                'publication_state' => 'published',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ], ['public_id'], ['original_title', 'publication_state', 'updated_at']);
        $workId = (int) Work::query()->where('public_id', $workPub)->value('id');

        // 4) Raw SQL write path
        DB::connection('pgsql')->statement(
            "INSERT INTO data_sources (key, name, license_id, trust_status, created_at, updated_at) VALUES (?, ?, ?, 'approved', now(), now())",
            ['raw-sql-src', 'AutoWarm Raw SQL Source', $ccById]
        );
        $sourceId = (int) DB::table('data_sources')->where('key', 'raw-sql-src')->value('id');

        // 5) PostgreSQL COPY staging -> canonical merge of 50 localized_slugs rows
        DB::connection('pgsql_direct')->transaction(function () use ($trId): void {
            /** @var PDO $pdo */
            $pdo = DB::connection('pgsql_direct')->getPdo();
            $pdo->exec('CREATE TEMP TABLE slug_copy_stage (surah_id BIGINT, slug TEXT, normalized_slug TEXT) ON COMMIT DROP');

            $surahRows = [];
            for ($s = 1; $s <= 50; $s++) {
                $surahRows[] = [
                    'public_id' => (string) Str::uuid(),
                    'number' => $s,
                    'canonical_verse_count' => 7,
                ];
            }
            DB::connection('pgsql_direct')->table('quran_surahs')->insert($surahRows);

            $copyRows = [];
            for ($s = 1; $s <= 50; $s++) {
                $slug = 'sure-batch-'.$s;
                $copyRows[] = "{$s}\t{$slug}\t{$slug}";
            }

            $this->assertTrue($pdo->pgsqlCopyFromArray('slug_copy_stage', $copyRows));

            $pdo->exec(<<<SQL
INSERT INTO localized_slugs (locale_id, entity_type, surah_id, slug, normalized_slug, is_current)
SELECT {$trId}, 'surah', surah_id, slug, normalized_slug, true
FROM slug_copy_stage
SQL);
        });

        // Worker drains outbox with ZERO visitor HTTP requests and ZERO manual cache:warm calls.
        $exit = Artisan::call('ehadis:projection:work', ['--once' => true]);
        $this->assertSame(0, $exit);

        $elapsedMs = (microtime(true) - $start) * 1000.0;
        $this->assertLessThan(5000.0, $elapsedMs);

        // Verify all outbox events & redis sink states are acked
        $this->assertSame(0, DB::table('outbox_events')->whereNull('processed_at')->count());
        $this->assertSame(
            0,
            DB::table('outbox_sink_states')->whereIn('sink_name', ['snapshot', 'redis'])->where('state', '!=', 'acked')->count()
        );

        $store = app(ReadModelStore::class);
        $resolver = app(SlugResolver::class);

        $warmCheck = QueryCounter::measure(function () use ($store, $resolver, $person, $workId, $sourceId): void {
            $this->assertTrue($store->atomicReadFull('dict', 1, 'global', 'locales')->isHit());
            $this->assertTrue($store->atomicReadFull('dict', 2, 'global', 'licenses')->isHit());
            $this->assertTrue($store->atomicReadFull('dict', RouteDictionary::ENTITY_ID_ROUTE_SEGMENTS, 'global', 'route_segments')->isHit());
            $this->assertTrue($store->atomicReadFull('person', $person->id, 'global', 'detail')->isHit());
            $this->assertTrue($store->atomicReadFull('work', $workId, 'global', 'detail')->isHit());
            $this->assertTrue($store->atomicReadFull('data_source', $sourceId, 'global', 'detail')->isHit());

            foreach ([1, 25, 50] as $surahId) {
                $res = $resolver->resolve('tr', 'surah', 'sure-batch-'.$surahId);
                $this->assertSame(SlugResolution::STATUS_FOUND, $res->status);
                $this->assertSame($surahId, $res->entityId);
            }
        });

        $warmCheck->assertZeroSql();
    }
}
