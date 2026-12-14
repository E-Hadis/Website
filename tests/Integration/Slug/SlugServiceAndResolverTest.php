<?php

declare(strict_types=1);

namespace Tests\Integration\Slug;

use App\Models\Locale;
use App\Models\Person;
use App\Models\Work;
use App\Services\ReadModel\CacheKey;
use App\Services\ReadModel\ProjectionMetrics;
use App\Services\ReadModel\ReadModelStore;
use App\Services\ReadModel\RedisCircuitBreaker;
use App\Services\Slug\InvalidSlugException;
use App\Services\Slug\RouteDictionary;
use App\Services\Slug\SlugNormalizer;
use App\Services\Slug\SlugResolution;
use App\Services\Slug\SlugResolver;
use App\Services\Slug\SlugService;
use App\Services\Slug\UrlBuilder;
use Database\Seeders\LocalizedRouteSegmentSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Tests\Integration\IntegrationTestCase;
use Tests\Integration\UsesCommittedDatabase;
use Tests\Support\QueryCounter;
use Tests\Support\RedisMonitor;

final class SlugServiceAndResolverTest extends IntegrationTestCase
{
    use UsesCommittedDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resetCommittedDatabase();

        app(RedisCircuitBreaker::class)->reset();
        app(ProjectionMetrics::class)->reset();
        Redis::connection('cache')->command('flushdb');

        $stateKeys = [CacheKey::head('dict', RouteDictionary::ENTITY_ID_ROUTE_SEGMENTS, 'global', 'route_segments')];
        for ($i = 1; $i <= 30; $i++) {
            $stateKeys[] = CacheKey::head('work', $i, 'global', 'urls');
            $stateKeys[] = CacheKey::head('person', $i, 'global', 'urls');
            $stateKeys[] = CacheKey::head('surah', $i, 'global', 'urls');
            foreach (['tr', 'en', 'ar', 'de'] as $loc) {
                foreach (['work', 'person', 'surah'] as $t) {
                    $stateKeys[] = CacheKey::head('slug', $i, $loc, $t);
                }
            }
        }
        Redis::connection('state')->command('del', [$stateKeys]);
    }

    public function test_write_driven_slug_and_url_resolution_run_zero_sql_and_one_redis_round_trip(): void
    {
        (new LocalizedRouteSegmentSeeder)->run();

        $work = Work::query()->create([
            'public_id' => (string) Str::uuid(),
            'original_title' => 'Sahih al-Bukhari',
            'publication_state' => 'published',
        ]);

        /** @var SlugService $slugService */
        $slugService = app(SlugService::class);
        $slugService->assignCurrent('tr', 'work', $work->id, 'Sahih-i Buhari', $work->public_id);
        $slugService->assignCurrent('en', 'work', $work->id, 'Sahih al-Bukhari', $work->public_id);

        Artisan::call('ehadis:projection:work', ['--once' => true]);

        /** @var SlugResolver $resolver */
        $resolver = app(SlugResolver::class);
        /** @var UrlBuilder $urlBuilder */
        $urlBuilder = app(UrlBuilder::class);

        // Warm Lua SHA1 caches once before measuring warm path.
        $resolver->resolve('tr', 'work', 'sahih-i-buhari');
        $urlBuilder->entity('tr', 'work', $work->id);

        $queryReport = QueryCounter::measure(function () use ($resolver, $urlBuilder, $work): void {
            $redisResolve = RedisMonitor::measure(fn (): SlugResolution => $resolver->resolve('tr', 'work', 'sahih-i-buhari'));
            $redisResolve->assertMaxRedisRoundTrips(1, 'cache');

            /** @var SlugResolution $resolution */
            $resolution = $redisResolve->result();
            $this->assertSame(SlugResolution::STATUS_FOUND, $resolution->status);
            $this->assertSame($work->id, $resolution->entityId);
            $this->assertSame('sahih-i-buhari', $resolution->canonicalSlug);

            $trUrl = $urlBuilder->entity('tr', 'work', $work->id, $work->public_id, ['bolum', '1']);
            $enUrl = $urlBuilder->entity('en', 'work', $work->id, $work->public_id);

            $this->assertSame('/tr/eserler/sahih-i-buhari/bolum/1', $trUrl);
            $this->assertSame('/en/works/sahih-al-bukhari', $enUrl);
            $this->assertStringNotContainsString('?', $trUrl);
            $this->assertStringNotContainsString('?', $enUrl);
        });

        $queryReport->assertZeroSql();

        // Fallback URL for missing locale uses stable ID without query strings.
        $deFallback = $urlBuilder->entity('de', 'work', $work->id, $work->public_id);
        $this->assertSame('/de/werke/id/'.$work->public_id, $deFallback);
        $this->assertStringNotContainsString('?', $deFallback);
    }

    public function test_localized_slugs_database_constraints_enforce_single_target_and_alias_uniqueness(): void
    {
        (new LocalizedRouteSegmentSeeder)->run();
        $trId = Locale::query()->where('code', 'tr')->value('id');
        $work = Work::query()->create([
            'public_id' => (string) Str::uuid(),
            'original_title' => 'Constraint Work A',
            'publication_state' => 'published',
        ]);
        $workB = Work::query()->create([
            'public_id' => (string) Str::uuid(),
            'original_title' => 'Constraint Work B',
            'publication_state' => 'published',
        ]);

        // 0 targets filled -> CHECK failure
        try {
            DB::table('localized_slugs')->insert([
                'locale_id' => $trId,
                'entity_type' => 'work',
                'slug' => 'zero-target',
                'normalized_slug' => 'zero-target',
                'is_current' => true,
            ]);
            $this->fail('Expected CHECK violation for 0 target columns.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        // 2 targets filled -> CHECK failure
        try {
            DB::table('localized_slugs')->insert([
                'locale_id' => $trId,
                'entity_type' => 'work',
                'surah_id' => 1,
                'work_id' => $work->id,
                'slug' => 'two-targets',
                'normalized_slug' => 'two-targets',
                'is_current' => true,
            ]);
            $this->fail('Expected CHECK violation for 2 target columns.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        // entity_type='surah' with person_id -> CHECK failure
        try {
            DB::table('localized_slugs')->insert([
                'locale_id' => $trId,
                'entity_type' => 'surah',
                'person_id' => 1,
                'slug' => 'mismatch-type',
                'normalized_slug' => 'mismatch-type',
                'is_current' => true,
            ]);
            $this->fail('Expected CHECK violation for mismatched entity_type and FK column.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        // is_current=true with retired_at non-null -> CHECK failure
        try {
            DB::table('localized_slugs')->insert([
                'locale_id' => $trId,
                'entity_type' => 'work',
                'work_id' => $work->id,
                'slug' => 'bad-retired',
                'normalized_slug' => 'bad-retired',
                'is_current' => true,
                'retired_at' => now(),
            ]);
            $this->fail('Expected CHECK violation for is_current=true with retired_at.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        // Insert current slug and attempt second current slug for same entity -> partial unique 23505
        DB::table('localized_slugs')->insert([
            'locale_id' => $trId,
            'entity_type' => 'work',
            'work_id' => $work->id,
            'slug' => 'unique-a',
            'normalized_slug' => 'unique-a',
            'is_current' => true,
        ]);

        try {
            DB::table('localized_slugs')->insert([
                'locale_id' => $trId,
                'entity_type' => 'work',
                'work_id' => $work->id,
                'slug' => 'unique-b',
                'normalized_slug' => 'unique-b',
                'is_current' => true,
            ]);
            $this->fail('Expected partial unique index violation for second is_current=true row.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        // Retire unique-a and verify another work CANNOT claim the retired alias
        DB::table('localized_slugs')->where('work_id', $work->id)->update(['is_current' => false, 'retired_at' => now()]);

        try {
            DB::table('localized_slugs')->insert([
                'locale_id' => $trId,
                'entity_type' => 'work',
                'work_id' => $workB->id,
                'slug' => 'unique-a',
                'normalized_slug' => 'unique-a',
                'is_current' => true,
            ]);
            $this->fail('Expected unique index violation assigning retired alias to another entity.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_unicode_normalization_reserved_rejection_and_single_hop_301_with_subsegments(): void
    {
        (new LocalizedRouteSegmentSeeder)->run();

        /** @var SlugNormalizer $normalizer */
        $normalizer = app(SlugNormalizer::class);
        $this->assertSame('ilim-serh', $normalizer->normalize('  İlim — Şerh  ', 'tr'));
        $this->assertSame('ilim-ve-serh', $normalizer->normalize('İlim ve Şerh', 'tr'));
        $this->assertSame('الفاتحة', $normalizer->normalize('اَلْفَاتِحَةُ', 'ar'));

        foreach (['bad/path', 'bad..path', "ctrl\x01char", 'enc%2fslash'] as $unsafe) {
            try {
                $normalizer->assertSafeInput($unsafe);
                $this->fail("Expected InvalidSlugException for unsafe input [{$unsafe}].");
            } catch (InvalidSlugException) {
                $this->addToAssertionCount(1);
            }
        }

        /** @var SlugService $slugService */
        $slugService = app(SlugService::class);
        foreach (['ara', 'id', 'dokumantasyon', 'kuran'] as $reserved) {
            try {
                $slugService->assignCurrent('tr', 'surah', 1, $reserved);
                $this->fail("Expected reserved rejection for [{$reserved}].");
            } catch (InvalidSlugException) {
                $this->addToAssertionCount(1);
            }
        }

        // Ensure real surah row exists for localized_slugs.surah_id FK (TASK-0311).
        DB::connection('pgsql_direct')->table('quran_surahs')->insert([
            'public_id' => (string) Str::uuid(),
            'number' => 1,
            'canonical_verse_count' => 7,
        ]);

        // Rename surah 1 three times and verify oldest alias redirects in ONE hop preserving verse segment /2!
        $slugService->assignCurrent('tr', 'surah', 1, 'fatiha-v1');
        $slugService->assignCurrent('tr', 'surah', 1, 'fatiha-v2');
        $slugService->assignCurrent('tr', 'surah', 1, 'fatiha-final');
        $slugService->assignCurrent('ar', 'surah', 1, 'الفاتحة');

        Artisan::call('ehadis:projection:work', ['--once' => true]);

        /** @var SlugResolver $resolver */
        $resolver = app(SlugResolver::class);

        $aliasResolution = $resolver->resolve('tr', 'surah', 'fatiha-v1', ['2']);
        $this->assertSame(SlugResolution::STATUS_REDIRECT, $aliasResolution->status);
        $this->assertSame('fatiha-final', $aliasResolution->canonicalSlug);
        $this->assertSame('/tr/kuran/fatiha-final/2', $aliasResolution->redirectUrl);

        $arResolution = $resolver->resolve('ar', 'surah', 'اَلْفَاتِحَةُ', ['2']);
        $this->assertSame(SlugResolution::STATUS_FOUND, $arResolution->status);
        $this->assertSame('الفاتحة', $arResolution->canonicalSlug);
    }

    public function test_concurrent_slug_insert_race_resolves_with_deterministic_suffix(): void
    {
        (new LocalizedRouteSegmentSeeder)->run();

        $p1 = Person::query()->create(['public_id' => (string) Str::uuid(), 'display_name_fallback' => 'Race A', 'identity_state' => 'verified']);
        $p2 = Person::query()->create(['public_id' => (string) Str::uuid(), 'display_name_fallback' => 'Race B', 'identity_state' => 'verified']);

        $makeScript = static fn (int $personId, string $pubId): string => sprintf(<<<'PHP'
require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$slug = app(App\Services\Slug\SlugService::class)->assignCurrent('tr', 'person', %d, 'ortak-ravi', '%s');
echo $slug->normalized_slug;
PHP, $personId, $pubId);

        $procs = [];
        $pipesList = [];
        foreach ([[$p1->id, $p1->public_id], [$p2->id, $p2->public_id]] as [$id, $pub]) {
            $proc = proc_open(['php', '-r', $makeScript($id, $pub)], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path());
            $this->assertIsResource($proc);
            fclose($pipes[0]);
            $procs[] = $proc;
            $pipesList[] = $pipes;
        }

        $assigned = [];
        foreach ($procs as $idx => $proc) {
            $out = stream_get_contents($pipesList[$idx][1]);
            $err = stream_get_contents($pipesList[$idx][2]);
            fclose($pipesList[$idx][1]);
            fclose($pipesList[$idx][2]);
            $code = proc_close($proc);
            $this->assertSame(0, $code, "Race child {$idx} failed: {$err}");
            $assigned[] = trim((string) $out);
        }

        sort($assigned);
        $this->assertContains('ortak-ravi', $assigned);
        $suffixed = array_values(array_filter($assigned, static fn (string $s): bool => str_starts_with($s, 'ortak-ravi-ehd-')));
        $this->assertCount(1, $suffixed);
    }

    public function test_draft_withdrawn_negative_cache_invalidation_and_snapshot_recovery(): void
    {
        (new LocalizedRouteSegmentSeeder)->run();

        $draftWork = Work::query()->create([
            'public_id' => (string) Str::uuid(),
            'original_title' => 'Draft Work Slug',
            'publication_state' => 'draft',
        ]);

        /** @var SlugService $slugService */
        $slugService = app(SlugService::class);
        $slugService->assignCurrent('tr', 'work', $draftWork->id, 'taslak-eser', $draftWork->public_id);
        Artisan::call('ehadis:projection:work', ['--once' => true]);

        /** @var SlugResolver $resolver */
        $resolver = app(SlugResolver::class);

        // Draft entity must NOT be exposed even though localized_slugs row exists; negative cache captures 404.
        $this->assertSame(SlugResolution::STATUS_NOT_FOUND, $resolver->resolve('tr', 'work', 'taslak-eser')->status);

        // Negative cache hit takes 0 SQL queries.
        $negQueries = QueryCounter::measure(fn (): SlugResolution => $resolver->resolve('tr', 'work', 'taslak-eser'));
        $negQueries->assertZeroSql();
        $this->assertSame(SlugResolution::STATUS_NOT_FOUND, $negQueries->result()->status);

        // Publishing draft automatically invalidates negative cache via worker & exposes slug!
        $draftWork->update(['publication_state' => 'published']);
        Artisan::call('ehadis:projection:work', ['--once' => true]);

        $publishedRes = $resolver->resolve('tr', 'work', 'taslak-eser');
        $this->assertSame(SlugResolution::STATUS_FOUND, $publishedRes->status);

        // Eviction recovery on redis-cache rebuilds directly from read_model_snapshots without error.
        Redis::connection('cache')->command('flushdb');
        $recoveredRes = $resolver->resolve('tr', 'work', 'taslak-eser');
        $this->assertSame(SlugResolution::STATUS_FOUND, $recoveredRes->status);

        // Withdraw entity -> dependency cascade marks slug withdrawn (no 200 / no 301).
        $draftWork->update(['publication_state' => 'withdrawn']);
        Artisan::call('ehadis:projection:work', ['--once' => true]);

        $withdrawnRes = $resolver->resolve('tr', 'work', 'taslak-eser');
        $this->assertSame(SlugResolution::STATUS_WITHDRAWN, $withdrawnRes->status);

        // ReadModelStore & UrlBuilder fallback check on withdrawn entity never emits slug path.
        $fallbackPath = app(UrlBuilder::class)->entity('tr', 'work', $draftWork->id, $draftWork->public_id);
        $this->assertSame('/tr/eserler/id/'.$draftWork->public_id, $fallbackPath);

        // Sanity check unused import warning avoidance
        $this->assertInstanceOf(ReadModelStore::class, app(ReadModelStore::class));
    }

    public function test_slug_migration_supports_clean_rollback_and_forward(): void
    {
        $this->assertSame(0, Artisan::call('migrate:rollback', [
            '--database' => 'pgsql_direct',
            '--step' => 1,
            '--force' => true,
        ]));

        $this->assertSame(0, Artisan::call('migrate', [
            '--database' => 'pgsql_direct',
            '--force' => true,
        ]));
    }
}
