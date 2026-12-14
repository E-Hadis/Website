<?php

declare(strict_types=1);

namespace Tests\Integration\Import;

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

class TopicImportTest extends IntegrationTestCase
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

        $this->tempDir = sys_get_temp_dir().'/ehadis-topic-test-'.bin2hex(random_bytes(4));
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

    public function test_deep_topic_hierarchy_cycle_guard_multi_evidence_and_no_reader_warm(): void
    {
        $dbPath = $this->createFixtureSqlite();

        $reg = $this->app->make(SourceRegistryService::class)->register(
            sourceKey: 'hadith-kg',
            externalVersion: 'v1.0-topic-test',
            sha256: hash_file('sha256', $dbPath) ?: str_repeat('d', 64),
            rawUri: $dbPath,
            manifest: ['offset_convention' => ['detected' => 'unicode_codepoints']],
        );
        $sourceVersion = $reg['source_version'];

        $pipeline = $this->app->make(ImportPipeline::class);
        foreach (['books', 'hadiths', 'meaning_groups', 'topics'] as $step) {
            $pipeline->execute($sourceVersion, $dbPath, ['step' => $step, 'chunk_size' => 50]);
        }

        $conn = DB::connection('pgsql_direct');

        // 1. 6 deep nodes + 3 cycle nodes = 9 topic rows; only Arabic translation (no fabricated locales/descriptions).
        $this->assertSame(9, $conn->table('topics')->count());
        $this->assertSame(9, $conn->table('topic_translations')->count());
        $this->assertSame(0, $conn->table('topic_translations')->whereNotNull('description')->count());

        // 2. Cycle edge (10 -> 11 -> 12 -> 10) quarantined by TopicCycleGuard without aborting other nodes.
        $this->assertSame(1, $conn->table('import_issues')->where('code', 'topic_cycle_detected')->count());

        // 3. Verify DB trigger rejects indirect cycle directly as well (root 1 -> leaf 6).
        $topic1Id = (int) $conn->table('topics')->where('code', 'hk-1')->value('id');
        $topic6Id = (int) $conn->table('topics')->where('code', 'hk-6')->value('id');

        $dbCycleRejected = false;
        try {
            $conn->table('topics')->where('id', $topic1Id)->update(['parent_id' => $topic6Id]);
        } catch (QueryException) {
            $dbCycleRejected = true;
        }
        $this->assertTrue($dbCycleRejected, 'PostgreSQL recursive trigger must reject indirect topic cycle 1 -> 6.');

        // 4. Deduplicated hadith_topics pair + multiple independent topic_assignment_evidence rows.
        $hadithId = (int) $conn->table('import_mappings')
            ->where('source_table', 'meaning_groups')
            ->where('target_type', 'hadith')
            ->where('external_id', '500')
            ->value('target_id');

        $this->assertSame(1, $conn->table('hadith_topics')->where('hadith_id', $hadithId)->where('topic_id', $topic6Id)->count());
        $this->assertSame(1, $conn->table('topic_assignment_evidence')->where('hadith_id', $hadithId)->where('topic_id', $topic6Id)->count());

        // Second independent editorial evidence on the SAME (hadith_id, topic_id) pair.
        $conn->insert(
            'INSERT INTO hadith_topics (hadith_id, topic_id, review_state) VALUES (?, ?, ?) ON CONFLICT (hadith_id, topic_id) DO NOTHING',
            [$hadithId, $topic6Id, 'verified']
        );
        $conn->table('topic_assignment_evidence')->insert([
            'hadith_id' => $hadithId,
            'topic_id' => $topic6Id,
            'origin' => 'editorial',
            'explanation' => 'Confirmed against classical chapter heading.',
            'review_state' => 'verified',
        ]);

        $this->assertSame(1, $conn->table('hadith_topics')->where('hadith_id', $hadithId)->where('topic_id', $topic6Id)->count());
        $this->assertSame(2, $conn->table('topic_assignment_evidence')->where('hadith_id', $hadithId)->where('topic_id', $topic6Id)->count());

        // 5. No-reader auto-warm via ProjectionWorker -> Redis HIT for topic 6 (5 ancestors + hadith_count=1) and hadith.
        $worker = $this->app->make(ProjectionWorker::class);
        for ($i = 0; $i < 15; $i++) {
            $processed = $worker->runOnce(50);
            if ($processed === 0) {
                break;
            }
        }

        $store = $this->app->make(ReadModelStore::class);

        $topicRead = $store->atomicReadFull('topic', $topic6Id, 'global', 'detail');
        $this->assertSame('HIT', $topicRead->status);
        /** @var array<string, mixed> $topicBody */
        $topicBody = json_decode((string) $topicRead->body, true, 512, JSON_THROW_ON_ERROR);
        $this->assertCount(5, $topicBody['ancestors']);
        $this->assertSame(1, $topicBody['hadith_count']);
        $this->assertSame(['ar'], array_keys($topicBody['translations']));

        $hadithRead = $store->atomicReadFull('hadith', $hadithId, 'global', 'detail');
        $this->assertSame('HIT', $hadithRead->status);
        /** @var array<string, mixed> $hadithBody */
        $hadithBody = json_decode((string) $hadithRead->body, true, 512, JSON_THROW_ON_ERROR);
        $this->assertCount(1, $hadithBody['topics']);
        $this->assertSame('hk-6', $hadithBody['topics'][0]['code']);
    }

    private function createFixtureSqlite(): string
    {
        $path = $this->tempDir.'/topics.db';
        $db = new SQLite3($path);

        $db->exec('CREATE TABLE books (id INTEGER PRIMARY KEY, name TEXT, author_no INTEGER, author_name TEXT, author_death_year INTEGER, city TEXT, dar TEXT, tabaa TEXT, tasnif_no INTEGER, tasnif TEXT, hadith_qty INTEGER)');
        $db->exec("INSERT INTO books VALUES (1, 'صحيح البخاري', 1, 'البخاري', 256, NULL, NULL, NULL, 1, 'الصحاح', 1)");

        $db->exec('CREATE TABLE hadiths (id INTEGER PRIMARY KEY, book_id INTEGER, no_inbook TEXT, page_no TEXT, type_no INTEGER, type TEXT, matn_no INTEGER, matn TEXT, group_id INTEGER, takhrij TEXT, taraf_nass TEXT, nass TEXT, matn_start INTEGER, matn_end INTEGER)');
        $db->exec("INSERT INTO hadiths VALUES (100, 1, '1', '1', 1, 'مرفوع', 1, 'صحيح', 500, NULL, 'إنما الأعمال', 'إنما الأعمال بالنيات', 0, 20)");

        $db->exec('CREATE TABLE meaning_groups (id INTEGER PRIMARY KEY, taraf_id INTEGER, is_qudsi INTEGER, matn_no INTEGER, sahaba_qty INTEGER, repeat_qty INTEGER, nass TEXT)');
        $db->exec("INSERT INTO meaning_groups VALUES (500, 500, 0, 1, 1, 1, 'إنما الأعمال بالنيات')");

        $db->exec('CREATE TABLE topics (id INTEGER PRIMARY KEY, name TEXT, parent_id INTEGER, level INTEGER, lft INTEGER, rgt INTEGER, tree_id INTEGER, group_id INTEGER)');
        // 6-level deep tree: 1 -> 2 -> 3 -> 4 -> 5 -> 6 (leaf linked to group_id 500)
        $db->exec("INSERT INTO topics VALUES (1, 'موضوعات الحديث', NULL, 0, 1, 12, 1, NULL)");
        $db->exec("INSERT INTO topics VALUES (2, 'الإيمان', 1, 1, 2, 11, 1, NULL)");
        $db->exec("INSERT INTO topics VALUES (3, 'النية والإخلاص', 2, 2, 3, 10, 1, NULL)");
        $db->exec("INSERT INTO topics VALUES (4, 'الأعمال بالنيات', 3, 3, 4, 9, 1, NULL)");
        $db->exec("INSERT INTO topics VALUES (5, 'أثر النية في العمل', 4, 4, 5, 8, 1, NULL)");
        $db->exec("INSERT INTO topics VALUES (6, 'إنما الأعمال بالنيات', 5, 5, 6, 7, 1, 500)");

        // 3-node cycle: 10 -> 11 -> 12 -> 10
        $db->exec("INSERT INTO topics VALUES (10, 'دورة أ', 12, 1, 20, 25, 2, NULL)");
        $db->exec("INSERT INTO topics VALUES (11, 'دورة ب', 10, 2, 21, 24, 2, NULL)");
        $db->exec("INSERT INTO topics VALUES (12, 'دورة ج', 11, 3, 22, 23, 2, NULL)");

        $db->close();

        return $path;
    }
}
