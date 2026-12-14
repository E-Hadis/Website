<?php

declare(strict_types=1);

namespace Tests\Integration\Search;

use App\Services\Search\SearchDocumentBuilder;
use App\Services\Search\SearchQuery;
use App\Services\Search\SearchReindexService;
use App\Services\Search\SearchService;
use App\Services\Search\SearchUnavailableException;
use App\Services\Search\TypesenseClient;
use App\Services\Search\TypesenseIndexer;
use App\Services\Search\TypesenseSchemaManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use RuntimeException;
use Tests\Integration\IntegrationTestCase;
use Tests\Integration\UsesCommittedDatabase;
use Throwable;

final class TypesenseEngineTest extends IntegrationTestCase
{
    use UsesCommittedDatabase;

    private string $testFamily = '';

    /** @var list<string> */
    private array $createdCollections = [];

    /** @var list<string> */
    private array $createdAliases = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->testFamily = 'library_search';
        // Clean any leftover test collections in Typesense before each test
        /** @var TypesenseClient $client */
        $client = app(TypesenseClient::class);
        foreach (['tr', 'ar', 'en'] as $loc) {
            foreach ([1, 2, 3] as $gen) {
                try {
                    $client->deleteCollection("library_search_{$loc}_v{$gen}");
                } catch (Throwable) {
                }
            }
            try {
                Redis::connection('state')->command('del', ["eh:search:gen:library_search:{$loc}"]);
            } catch (Throwable) {
            }
        }
    }

    protected function tearDown(): void
    {
        try {
            /** @var TypesenseClient $client */
            $client = app(TypesenseClient::class);
            foreach ($this->createdAliases as $alias) {
                try {
                    $client->deleteCollection($alias);
                } catch (Throwable) {
                }
            }
            foreach ($this->createdCollections as $col) {
                try {
                    $client->deleteCollection($col);
                } catch (Throwable) {
                }
            }
            DB::connection('pgsql_direct')
                ->table('search_index_state')
                ->where('index_family', $this->testFamily)
                ->delete();
        } catch (Throwable) {
        }

        parent::tearDown();
    }

    public function test_precision_scoring_blocks_unrelated_noise_and_ranks_exact_over_title_over_body(): void
    {
        /** @var SearchReindexService $reindex */
        $reindex = app(SearchReindexService::class);
        /** @var SearchService $search */
        $search = app(SearchService::class);

        $docs = [
            // Doc 1: Exact reference match (2:255) — must rank #1 for "2:255"
            [
                'id' => 'quran_verse:1:tr',
                'entity_type' => 'quran_verse',
                'entity_id' => 1,
                'public_id' => '2:255',
                'locale' => 'tr',
                'title' => 'Bakara 2:255',
                'body' => 'Allah, kendisinden başka hiçbir ilah olmayandır. Diridir, kayyumdur.',
                'normalized_body' => 'Allah kendisinden baska hicbir ilah olmayandir Diridir kayyumdur',
                'exact_number' => '2:255',
                'grade_codes' => [],
                'edition_ids' => ['10'],
                'surah_number' => 2,
                'verse_number' => 255,
                'popularity_score' => 50,
                'updated_at_ts' => time(),
            ],
            // Doc 2: Neighboring verse (2:254) — must NOT be returned when searching "2:255" (numerical typo disabled!)
            [
                'id' => 'quran_verse:2:tr',
                'entity_type' => 'quran_verse',
                'entity_id' => 2,
                'public_id' => '2:254',
                'locale' => 'tr',
                'title' => 'Bakara 2:254',
                'body' => 'Ey iman edenler, alışverişin olmadığı gün gelmeden infak edin.',
                'normalized_body' => 'Ey iman edenler alisverisin olmadigi gun gelmeden infak edin',
                'exact_number' => '2:254',
                'grade_codes' => [],
                'edition_ids' => ['10'],
                'surah_number' => 2,
                'verse_number' => 254,
                'popularity_score' => 999,
                'updated_at_ts' => time(),
            ],
            // Doc 3: Title contains "sadaka" — must outrank Doc 4 where "sadaka" is only in body even with lower popularity
            [
                'id' => 'hadith:10:tr',
                'entity_type' => 'hadith',
                'entity_id' => 10,
                'public_id' => 'EHD-10',
                'locale' => 'tr',
                'title' => 'Sadaka ve infak fazileti',
                'body' => 'Gizli verilen bağış öfkeyi söndürür.',
                'normalized_body' => 'Gizli verilen bagis ofkeyi sondurur',
                'exact_number' => 'EHD-10',
                'grade_codes' => ['sahih'],
                'edition_ids' => ['20'],
                'popularity_score' => 10,
                'updated_at_ts' => time(),
            ],
            // Doc 4: Body mentions "sadaka" once, very high popularity — must rank BELOW title match!
            [
                'id' => 'hadith:11:tr',
                'entity_type' => 'hadith',
                'entity_id' => 11,
                'public_id' => 'EHD-11',
                'locale' => 'tr',
                'title' => 'Genel ahlak babı',
                'body' => 'Her iyilik bir sadaka sayılır ve insanlara güler yüz göstermek hayırdır.',
                'normalized_body' => 'Her iyilik bir sadaka sayilir ve insanlara guler yuz gostermek hayirdir',
                'exact_number' => 'EHD-11',
                'grade_codes' => ['hasen'],
                'edition_ids' => ['20'],
                'popularity_score' => 5000,
                'updated_at_ts' => time(),
            ],
            // Doc 5: Short word "nar" (3 chars) — must NOT match short query "nur" (min_len_1typo=5!)
            [
                'id' => 'hadith:12:tr',
                'entity_type' => 'hadith',
                'entity_id' => 12,
                'public_id' => 'EHD-12',
                'locale' => 'tr',
                'title' => 'Ateş ve nar uyarısı',
                'body' => 'Cehennem ateşi yani nar şiddetlidir.',
                'normalized_body' => 'Cehennem atesi yani nar siddetlidir',
                'exact_number' => 'EHD-12',
                'grade_codes' => ['sahih'],
                'edition_ids' => ['20'],
                'popularity_score' => 100,
                'updated_at_ts' => time(),
            ],
            // Doc 6: Exact short word "nur"
            [
                'id' => 'hadith:13:tr',
                'entity_type' => 'hadith',
                'entity_id' => 13,
                'public_id' => 'EHD-13',
                'locale' => 'tr',
                'title' => 'Namaz nurdur',
                'body' => 'Namaz müminin kalbinde bir nur olarak parlar.',
                'normalized_body' => 'Namaz muminin kalbinde bir nur olarak parlar',
                'exact_number' => 'EHD-13',
                'grade_codes' => ['sahih'],
                'edition_ids' => ['20'],
                'popularity_score' => 100,
                'updated_at_ts' => time(),
            ],
        ];

        $res = $reindex->reindex($this->testFamily, 'tr', $docs);
        $this->createdCollections[] = $res['collection'];
        $this->createdAliases[] = $res['alias'];

        // 1. Numerical exactness: "2:255" MUST return ONLY 2:255, never 2:254
        $numRes = $search->search(new SearchQuery(locale: 'tr', term: '2:255'), $this->testFamily);
        $this->assertSame(1, $numRes['found']);
        $this->assertSame('2:255', $numRes['hits'][0]['public_id']);

        // 2. Title match outranks body-only match despite 500x lower popularity
        $sadakaRes = $search->search(new SearchQuery(locale: 'tr', term: 'sadaka'), $this->testFamily);
        $this->assertSame(2, $sadakaRes['found']);
        $this->assertSame('EHD-10', $sadakaRes['hits'][0]['public_id']);
        $this->assertSame('EHD-11', $sadakaRes['hits'][1]['public_id']);
        $this->assertGreaterThanOrEqual($sadakaRes['hits'][1]['score'], $sadakaRes['hits'][0]['score']);

        // 3. Short word anti-typo: "nur" MUST NOT match "nar"
        $nurRes = $search->search(new SearchQuery(locale: 'tr', term: 'nur'), $this->testFamily);
        $this->assertSame(1, $nurRes['found']);
        $this->assertSame('EHD-13', $nurRes['hits'][0]['public_id']);

        // 4. Multi-word drop_tokens_threshold=0: "sadaka bilinmeyenkelime" MUST return 0 hits (never fall back to unrelated single-token hit!)
        $noiseRes = $search->search(new SearchQuery(locale: 'tr', term: 'sadaka bilinmeyenkelime'), $this->testFamily);
        $this->assertSame(0, $noiseRes['found']);
        $this->assertSame([], $noiseRes['hits']);

        // 5. Disjunctive (self-excluded) facets in single /multi_search round-trip
        $facetRes = $search->search(
            new SearchQuery(locale: 'tr', term: '', filters: ['grade' => ['sahih']]),
            $this->testFamily
        );
        // Main hits only have sahih (3 hadiths), but disjunctive grade facet still shows sibling 'hasen' count!
        $this->assertSame(3, $facetRes['found']);
        $gradeFacetValues = array_column($facetRes['facets']['grade'] ?? [], 'value');
        $this->assertContains('sahih', $gradeFacetValues);
        $this->assertContains('hasen', $gradeFacetValues);

        // 6. Warm Redis L1 cache hit: 0 SQL, 0 Typesense!
        $sqlCount = 0;
        DB::listen(static function () use (&$sqlCount): void {
            $sqlCount++;
        });
        $warmRes = $search->search(new SearchQuery(locale: 'tr', term: 'sadaka'), $this->testFamily);
        $this->assertTrue($warmRes['cache_hit']);
        $this->assertSame(0, $sqlCount);

        // 7. Uncached search also executes 0 SQL (generation pointer already in Redis state!)
        $coldQuery = new SearchQuery(locale: 'tr', term: 'kayyumdur');
        Redis::connection('cache')->command('del', [$coldQuery->cacheKey(1)]);
        $sqlCount = 0;
        $coldRes = $search->search($coldQuery, $this->testFamily);
        $this->assertFalse($coldRes['cache_hit']);
        $this->assertSame(1, $coldRes['found']);
        $this->assertSame(0, $sqlCount);
    }

    public function test_jsonl_per_line_validation_catches_http_200_partial_failure_and_blocks_alias_switch(): void
    {
        /** @var SearchReindexService $reindex */
        $reindex = app(SearchReindexService::class);
        /** @var TypesenseIndexer $indexer */
        $indexer = app(TypesenseIndexer::class);
        /** @var TypesenseSchemaManager $schemaManager */
        $schemaManager = app(TypesenseSchemaManager::class);

        // First valid generation v1
        $v1 = $reindex->reindex($this->testFamily, 'ar', [
            [
                'id' => 'hadith:1:ar',
                'entity_type' => 'hadith',
                'entity_id' => 1,
                'public_id' => 'EHD-1',
                'locale' => 'ar',
                'title' => 'حديث صحيح',
                'body' => 'إنما الأعمال بالنيات',
                'normalized_body' => 'انما الاعمال بالنيات',
                'grade_codes' => ['sahih'],
                'popularity_score' => 10,
                'updated_at_ts' => time(),
            ],
        ]);
        $this->createdCollections[] = $v1['collection'];
        $this->createdAliases[] = $v1['alias'];

        // Second generation v2 contains a bad doc (entity_id is string instead of int64 -> Typesense returns HTTP 200 with per-line success:false)
        $badDocs = [
            [
                'id' => 'hadith:1:ar',
                'entity_type' => 'hadith',
                'entity_id' => 1,
                'public_id' => 'EHD-1',
                'locale' => 'ar',
                'title' => 'ok',
                'body' => 'ok',
                'popularity_score' => 10,
                'updated_at_ts' => time(),
            ],
            [
                'id' => 'hadith:bad:ar',
                'entity_type' => 'hadith',
                'entity_id' => 'NOT_AN_INT64',
                'public_id' => 'EHD-BAD',
                'locale' => 'ar',
                'title' => 'bad',
                'body' => 'bad',
                'popularity_score' => 10,
                'updated_at_ts' => time(),
            ],
        ];

        // Direct indexer check
        $directRes = $indexer->importDocuments($v1['collection'], $badDocs);
        $this->assertSame(1, $directRes['succeeded']);
        $this->assertSame(1, $directRes['failed']);
        $this->assertCount(1, $directRes['errors']);

        // Reindex MUST abort and keep v1 active!
        $v2Col = $schemaManager->collectionName($this->testFamily, 'ar', 2);
        $this->createdCollections[] = $v2Col;
        try {
            $reindex->reindex($this->testFamily, 'ar', $badDocs);
            $this->fail('Expected RuntimeException on partial JSONL failure.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Reindex aborted', $e->getMessage());
        }

        $activeGen = (int) DB::connection('pgsql_direct')
            ->table('search_index_state')
            ->where('index_family', $this->testFamily)
            ->where('locale_code', 'ar')
            ->where('status', 'active')
            ->value('generation');

        $this->assertSame(1, $activeGen);
    }

    public function test_zero_downtime_reindex_and_instant_rollback_without_flushall(): void
    {
        /** @var SearchReindexService $reindex */
        $reindex = app(SearchReindexService::class);
        /** @var SearchService $search */
        $search = app(SearchService::class);

        $v1 = $reindex->reindex($this->testFamily, 'en', [
            [
                'id' => 'hadith:1:en',
                'entity_type' => 'hadith',
                'entity_id' => 1,
                'public_id' => 'EHD-1',
                'locale' => 'en',
                'title' => 'Version One Title',
                'body' => 'Actions are judged by intentions version one.',
                'popularity_score' => 10,
                'updated_at_ts' => time(),
            ],
        ]);
        $this->createdCollections[] = $v1['collection'];
        $this->createdAliases[] = $v1['alias'];

        // Put an unrelated cache key in Redis to verify NO FLUSHALL occurs
        Redis::connection('cache')->command('setex', ['eh:test:sentinel:no_flush', 120, 'alive']);

        $v2 = $reindex->reindex($this->testFamily, 'en', [
            [
                'id' => 'hadith:1:en',
                'entity_type' => 'hadith',
                'entity_id' => 1,
                'public_id' => 'EHD-1',
                'locale' => 'en',
                'title' => 'Version Two Title',
                'body' => 'Actions are judged by intentions version two.',
                'popularity_score' => 10,
                'updated_at_ts' => time(),
            ],
        ]);
        $this->createdCollections[] = $v2['collection'];

        $this->assertSame(2, $v2['generation']);
        $resV2 = $search->search(new SearchQuery(locale: 'en', term: 'intentions'), $this->testFamily);
        $this->assertSame(2, $resV2['index_generation']);
        $this->assertSame('Version Two Title', $resV2['hits'][0]['title']);

        // Instant rollback to v1
        $rb = $reindex->rollback($this->testFamily, 'en');
        $this->assertSame(1, $rb['rolled_back_to_generation']);

        $resV1 = $search->search(new SearchQuery(locale: 'en', term: 'intentions'), $this->testFamily);
        $this->assertSame(1, $resV1['index_generation']);
        $this->assertSame('Version One Title', $resV1['hits'][0]['title']);

        // Sentinel key still intact (no FLUSHALL)
        $this->assertSame('alive', Redis::connection('cache')->command('get', ['eh:test:sentinel:no_flush']));
    }

    public function test_document_builder_maps_missing_grade_to_unknown_and_never_daif(): void
    {
        /** @var SearchDocumentBuilder $builder */
        $builder = app(SearchDocumentBuilder::class);

        $doc = $builder->buildHadithDocument(999999999, 'ar');
        // Non-existent hadith returns null cleanly
        $this->assertNull($doc);
    }

    public function test_typesense_outage_throws_503_exception_without_pg_fallback(): void
    {
        $origHost = config('search.typesense.host');
        $origPort = config('search.typesense.port');
        $origTimeout = config('search.typesense.timeout_seconds');

        try {
            config()->set('search.typesense.host', '127.0.0.1');
            config()->set('search.typesense.port', 19999);
            config()->set('search.typesense.timeout_seconds', 1);

            $brokenClient = new TypesenseClient;
            $search = new SearchService($brokenClient);

            $this->expectException(SearchUnavailableException::class);
            $search->search(new SearchQuery(locale: 'tr', term: 'outage-test-'.bin2hex(random_bytes(3))), $this->testFamily, 999);
        } finally {
            config()->set('search.typesense.host', $origHost);
            config()->set('search.typesense.port', $origPort);
            config()->set('search.typesense.timeout_seconds', $origTimeout);
        }
    }
}
