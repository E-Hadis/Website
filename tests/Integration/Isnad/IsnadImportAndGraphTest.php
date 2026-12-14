<?php

declare(strict_types=1);

namespace Tests\Integration\Isnad;

use App\Models\Locale;
use App\Services\Import\ImportPipeline;
use App\Services\Import\SourceRegistryService;
use App\Services\ReadModel\ProjectionWorker;
use App\Services\ReadModel\ReadModelStore;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use SQLite3;
use Tests\Integration\IntegrationTestCase;
use Tests\Integration\UsesCommittedDatabase;

class IsnadImportAndGraphTest extends IntegrationTestCase
{
    use UsesCommittedDatabase;

    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();
        Redis::connection('cache')->flushdb();
        Redis::connection('state')->flushdb();

        Locale::query()->firstOrCreate(
            ['code' => 'ar'],
            ['name' => 'Arabic', 'direction' => 'rtl', 'enabled' => true]
        );

        $this->tempDir = sys_get_temp_dir().'/ehadis-isnad-test-'.bin2hex(random_bytes(4));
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

    public function test_isnad_import_direction_constraints_edge_cases_and_zero_sql_graph_warm_read(): void
    {
        $dbPath = $this->createFixtureSqlite();

        $reg = $this->app->make(SourceRegistryService::class)->register(
            sourceKey: 'hadith-kg',
            externalVersion: 'isnad-v1',
            sha256: hash_file('sha256', $dbPath) ?: str_repeat('f', 64),
            rawUri: $dbPath,
            manifest: ['offset_convention' => ['detected' => 'unicode_codepoints']],
        );
        $sourceVersion = $reg['source_version'];

        $pipeline = $this->app->make(ImportPipeline::class);
        foreach (['books', 'rawis', 'hadiths', 'isnad', 'meaning_groups'] as $step) {
            $pipeline->execute($sourceVersion, $dbPath, ['step' => $step, 'chunk_size' => 50]);
        }

        $conn = DB::connection('pgsql_direct');

        // 5 chains imported: 1 (A->B->D), 2 (A->C->D), 3 (gap partial 0 & 3 -> 0 edges), 4 (cyclic A->B->A), 5 (anonymous rawi 99999)
        $this->assertSame(5, $conn->table('isnad_chains')->count());

        // Chain 3 (gap pos 0 & 3): completeness='partial', ZERO fabricated edges across gap.
        $chain3 = $conn->table('isnad_chains')->where('source_chain_key', 'sanad-3')->first();
        $this->assertNotNull($chain3);
        $this->assertSame('partial', $chain3->completeness);
        $this->assertSame(0, $conn->table('isnad_edges')->where('chain_id', $chain3->id)->count());

        // Chain 4 (duplicate person_id in same chain): completeness='cyclic_flagged', data preserved.
        $chain4 = $conn->table('isnad_chains')->where('source_chain_key', 'sanad-4')->first();
        $this->assertNotNull($chain4);
        $this->assertSame('cyclic_flagged', $chain4->completeness);
        $this->assertSame(3, $conn->table('isnad_nodes')->where('chain_id', $chain4->id)->count());

        // Chain 5 (unknown rawi 99999): person_id=NULL, original_name='rawi#99999', no fake person created.
        $chain5 = $conn->table('isnad_chains')->where('source_chain_key', 'sanad-5')->first();
        $this->assertNotNull($chain5);
        $anonNode = $conn->table('isnad_nodes')->where('chain_id', $chain5->id)->whereNull('person_id')->first();
        $this->assertNotNull($anonNode);
        $this->assertSame('rawi#99999', $anonNode->original_name);
        $this->assertSame('unknown', $anonNode->node_role);

        // Chain 1 grading recorded with chain_id FK.
        $chain1 = $conn->table('isnad_chains')->where('source_chain_key', 'sanad-1')->first();
        $this->assertNotNull($chain1);
        $this->assertSame(1, $conn->table('hadith_gradings')->where('chain_id', $chain1->id)->count());

        // Negative DB constraints: cross-chain edge rejected by composite FK, self-loop rejected by CHECK.
        $chain2 = $conn->table('isnad_chains')->where('source_chain_key', 'sanad-2')->first();
        $this->assertNotNull($chain2);
        $c1Node = (int) $conn->table('isnad_nodes')->where('chain_id', $chain1->id)->value('id');
        $c2Node = (int) $conn->table('isnad_nodes')->where('chain_id', $chain2->id)->value('id');

        $crossChainRejected = false;
        try {
            $conn->table('isnad_edges')->insert([
                'chain_id' => $chain1->id,
                'from_node_id' => $c1Node,
                'to_node_id' => $c2Node,
            ]);
        } catch (QueryException) {
            $crossChainRejected = true;
        }
        $this->assertTrue($crossChainRejected, 'Cross-chain edge must be rejected by composite FK.');

        $selfLoopRejected = false;
        try {
            $conn->table('isnad_edges')->insert([
                'chain_id' => $chain1->id,
                'from_node_id' => $c1Node,
                'to_node_id' => $c1Node,
            ]);
        } catch (QueryException) {
            $selfLoopRejected = true;
        }
        $this->assertTrue($selfLoopRejected, 'Self-loop edge must be rejected by CHECK constraint.');

        // Idempotent re-import of isnad produces 0 duplicates.
        $pipeline->execute($sourceVersion, $dbPath, ['step' => 'isnad', 'chunk_size' => 50]);
        $this->assertSame(5, $conn->table('isnad_chains')->count());

        // No-reader auto-warm via ProjectionWorker -> Redis HIT for hadith graph with 0 SQL warm read.
        $worker = $this->app->make(ProjectionWorker::class);
        for ($i = 0; $i < 20; $i++) {
            if ($worker->runOnce(100) === 0) {
                break;
            }
        }

        $hadithWithIsnadId = (int) $conn->table('import_mappings')
            ->where('source_table', 'meaning_groups')->where('target_type', 'hadith')->where('external_id', '500')
            ->value('target_id');
        $hadithWithoutIsnadId = (int) $conn->table('import_mappings')
            ->where('source_table', 'meaning_groups')->where('target_type', 'hadith')->where('external_id', '501')
            ->value('target_id');

        $store = $this->app->make(ReadModelStore::class);

        DB::connection('pgsql')->flushQueryLog();
        DB::connection('pgsql')->enableQueryLog();
        DB::connection('pgsql_direct')->flushQueryLog();
        DB::connection('pgsql_direct')->enableQueryLog();

        $graphRead = $store->atomicReadFull('hadith', $hadithWithIsnadId, 'global', 'graph');
        $emptyGraphRead = $store->atomicReadFull('hadith', $hadithWithoutIsnadId, 'global', 'graph');

        $sqlCount = count(DB::connection('pgsql')->getQueryLog()) + count(DB::connection('pgsql_direct')->getQueryLog());
        DB::connection('pgsql')->disableQueryLog();
        DB::connection('pgsql_direct')->disableQueryLog();

        $this->assertSame(0, $sqlCount, 'Warm graph reads from Redis must execute 0 SQL.');
        $this->assertSame('HIT', $graphRead->status);
        $this->assertSame('HIT', $emptyGraphRead->status);

        /** @var array<string, mixed> $graph */
        $graph = json_decode((string) $graphRead->body, true, 512, JSON_THROW_ON_ERROR);
        $this->assertTrue($graph['has_isnad']);
        $this->assertCount(5, $graph['chains']);

        // Verify no fabricated cross-edge between B and C (only attested edges A->B, B->D, A->C, C->D, etc.).
        $personBId = (int) $conn->table('import_mappings')->where('source_table', 'rawis')->where('external_id', '2')->value('target_id');
        $personCId = (int) $conn->table('import_mappings')->where('source_table', 'rawis')->where('external_id', '3')->value('target_id');
        $edgePairs = array_map(static fn (array $e): string => $e['from'].'->'.$e['to'], $graph['edges']);
        $this->assertNotContains('p:'.$personBId.'->p:'.$personCId, $edgePairs);
        $this->assertNotContains('p:'.$personCId.'->p:'.$personBId, $edgePairs);

        // Verify cyclic chain is flagged in graph payload.
        $cyclicChains = array_filter($graph['chains'], static fn (array $c): bool => $c['cyclic'] === true);
        $this->assertCount(1, $cyclicChains);

        // Verify hadith without chains caches valid empty graph (has_isnad: false).
        /** @var array<string, mixed> $emptyGraph */
        $emptyGraph = json_decode((string) $emptyGraphRead->body, true, 512, JSON_THROW_ON_ERROR);
        $this->assertFalse($emptyGraph['has_isnad']);
        $this->assertSame([], $emptyGraph['nodes']);
        $this->assertSame([], $emptyGraph['edges']);
        $this->assertSame([], $emptyGraph['chains']);
    }

    private function createFixtureSqlite(): string
    {
        $path = $this->tempDir.'/isnad.db';
        $db = new SQLite3($path);

        $db->exec('CREATE TABLE books (id INTEGER PRIMARY KEY, name TEXT, author_no INTEGER, author_name TEXT, author_death_year INTEGER, city TEXT, dar TEXT, tabaa TEXT, tasnif_no INTEGER, tasnif TEXT, hadith_qty INTEGER)');
        $db->exec("INSERT INTO books VALUES (1, 'صحيح البخاري', 4, 'البخاري', 256, NULL, NULL, NULL, 1, 'الصحاح', 2)");

        $db->exec('CREATE TABLE rawis (id INTEGER PRIMARY KEY, name TEXT, nickname TEXT, rank_no INTEGER, rank TEXT, tabaka TEXT, is_bukhari INTEGER, is_muslim INTEGER, has_ikhtilat INTEGER, has_tadlis INTEGER, riwaya_qty INTEGER, birth_year INTEGER, birth_year_raw TEXT, death_year INTEGER, death_year_raw TEXT, age_raw TEXT, profession TEXT, nasab TEXT, iqama TEXT, death_place TEXT, is_stub INTEGER)');
        $db->exec("INSERT INTO rawis VALUES (1, 'عمر بن الخطاب', NULL, 1, 'صحابي', '1', 1, 1, 0, 0, 10, NULL, NULL, 23, '23', NULL, NULL, NULL, NULL, NULL, 0)");
        $db->exec("INSERT INTO rawis VALUES (2, 'علقمة بن وقاص', NULL, 2, 'ثقة', '2', 1, 1, 0, 0, 10, NULL, NULL, 80, '80', NULL, NULL, NULL, NULL, NULL, 0)");
        $db->exec("INSERT INTO rawis VALUES (3, 'محمد بن إبراهيم', NULL, 2, 'ثقة', '3', 1, 1, 0, 0, 10, NULL, NULL, 120, '120', NULL, NULL, NULL, NULL, NULL, 0)");
        $db->exec("INSERT INTO rawis VALUES (4, 'محمد بن إسماعيل البخاري', NULL, 1, 'إمام', '11', 1, 0, 0, 0, 10, 194, '194', 256, '256', NULL, NULL, NULL, NULL, NULL, 0)");

        $db->exec('CREATE TABLE hadiths (id INTEGER PRIMARY KEY, book_id INTEGER, no_inbook TEXT, page_no TEXT, type_no INTEGER, type TEXT, matn_no INTEGER, matn TEXT, group_id INTEGER, takhrij TEXT, taraf_nass TEXT, nass TEXT, matn_start INTEGER, matn_end INTEGER)');
        $db->exec("INSERT INTO hadiths VALUES (100, 1, '1', '1', 1, 'مرفوع', 1, 'صحيح', 500, NULL, 'إنما الأعمال', 'إنما الأعمال بالنيات', 0, 20)");
        $db->exec("INSERT INTO hadiths VALUES (101, 1, '2', '2', 1, 'مرفوع', 1, 'صحيح', 501, NULL, 'حديث بلا إسناد', 'حديث بلا إسناد', 0, 14)");

        $db->exec('CREATE TABLE meaning_groups (id INTEGER PRIMARY KEY, taraf_id INTEGER, is_qudsi INTEGER, matn_no INTEGER, sahaba_qty INTEGER, repeat_qty INTEGER, nass TEXT)');
        $db->exec("INSERT INTO meaning_groups VALUES (500, 500, 0, 1, 1, 1, 'إنما الأعمال بالنيات')");
        $db->exec("INSERT INTO meaning_groups VALUES (501, 501, 0, 1, 1, 1, 'حديث بلا إسناد')");

        $db->exec('CREATE TABLE sanads (id INTEGER PRIMARY KEY, hadith_id INTEGER, matn_no INTEGER, matn TEXT, hukum TEXT, group_id INTEGER, takhrij INTEGER, max_rank INTEGER, length INTEGER)');
        // 1: A(1) -> B(2) -> D(4)
        $db->exec("INSERT INTO sanads VALUES (1, 100, 0, 'صحيح', 'إسناده متصل', 500, 1, 1, 3)");
        // 2: A(1) -> C(3) -> D(4)
        $db->exec("INSERT INTO sanads VALUES (2, 100, 0, 'صحيح', 'إسناده متصل', 500, 1, 1, 3)");
        // 3: Gap pos=0 & pos=3 -> partial, 0 edges
        $db->exec('INSERT INTO sanads VALUES (3, 100, 2, NULL, NULL, 500, 1, 1, 2)');
        // 4: Cyclic A(1) -> B(2) -> A(1)
        $db->exec('INSERT INTO sanads VALUES (4, 100, 2, NULL, NULL, 500, 1, 1, 3)');
        // 5: Unknown rawi 99999 -> person_id=NULL
        $db->exec('INSERT INTO sanads VALUES (5, 100, 2, NULL, NULL, 500, 1, 1, 2)');

        $db->exec('CREATE TABLE sanad_rawis (sanad_id INTEGER, pos INTEGER, rawi_id INTEGER)');
        $db->exec('INSERT INTO sanad_rawis VALUES (1, 0, 4), (1, 1, 2), (1, 2, 1)');
        $db->exec('INSERT INTO sanad_rawis VALUES (2, 0, 4), (2, 1, 3), (2, 2, 1)');
        $db->exec('INSERT INTO sanad_rawis VALUES (3, 0, 4), (3, 3, 1)');
        $db->exec('INSERT INTO sanad_rawis VALUES (4, 0, 1), (4, 1, 2), (4, 2, 1)');
        $db->exec('INSERT INTO sanad_rawis VALUES (5, 0, 4), (5, 1, 99999)');

        $db->close();

        return $path;
    }
}
