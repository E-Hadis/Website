<?php

declare(strict_types=1);

namespace Tests\Integration\Import;

use App\Models\Locale;
use App\Services\Import\ImportPipeline;
use App\Services\Import\SourceRegistryService;
use App\Services\ReadModel\ProjectionWorker;
use App\Services\ReadModel\ReadModelStore;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use SQLite3;
use Tests\Integration\IntegrationTestCase;
use Tests\Integration\UsesCommittedDatabase;

class Phase2AcceptanceTest extends IntegrationTestCase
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

        $this->tempDir = sys_get_temp_dir().'/ehadis-phase2-accept-'.bin2hex(random_bytes(4));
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

    public function test_phase2_e2e_partial_metadata_quarantine_idempotent_reimport_and_zero_sql_warm_reads(): void
    {
        $dbPath = $this->createPartialAndQuarantineFixture();

        $reg = $this->app->make(SourceRegistryService::class)->register(
            sourceKey: 'hadith-kg',
            externalVersion: 'phase2-accept-v1',
            sha256: hash_file('sha256', $dbPath) ?: str_repeat('e', 64),
            rawUri: $dbPath,
            manifest: ['offset_convention' => ['detected' => 'unicode_codepoints']],
        );
        $sourceVersion = $reg['source_version'];

        $pipeline = $this->app->make(ImportPipeline::class);
        $report1 = $pipeline->execute($sourceVersion, $dbPath, ['chunk_size' => 50]);

        $this->assertSame('completed_with_issues', $report1['state']);

        $conn = DB::connection('pgsql_direct');

        // 1. Missing metadata acceptance (§4.1.1):
        // - Book 2 has NO author, NO city, NO dar -> imported cleanly as work without fabricated values.
        $this->assertSame(2, $conn->table('works')->count());
        // - Rawi 2 is stub-only (name only) -> imported cleanly without fabricated dates/biographies.
        $this->assertSame(1, $conn->table('persons')->where('is_stub', true)->count());
        // - Hadith 101 has NULL grading -> 0 grading row (unknown != daif).
        $narration101Id = (int) $conn->table('import_mappings')
            ->where('source_table', 'hadiths')->where('target_type', 'narration')->where('external_id', '101')
            ->value('target_id');
        $this->assertSame(0, $conn->table('hadith_gradings')->where('narration_id', $narration101Id)->count());
        // - Narrator evaluation has citation_id=NULL & review_state='imported_unverified_citation'.
        $this->assertSame(1, $conn->table('narrator_evaluations')->whereNull('citation_id')->where('review_state', 'imported_unverified_citation')->count());
        // - Topic 2 is name-only child with no description & no fabricated translations.
        $this->assertSame(0, $conn->table('topic_translations')->whereNotNull('description')->count());

        // 2. Quarantine isolation: bad offset (hadith 102), orphan meaning group (888), topic cycle (10->11->10), invalid rawi eval (99999)
        // all quarantined without aborting valid rows.
        $issueCodes = $conn->table('import_issues')->pluck('code')->all();
        $this->assertContains('narration_invalid_offset', $issueCodes);
        $this->assertContains('orphan_meaning_group', $issueCodes);
        $this->assertContains('topic_cycle_detected', $issueCodes);
        $this->assertContains('narrator_mapping_missing', $issueCodes);

        // 3. Idempotent re-import: 0 duplicate rows and 0 spurious outbox events on unchanged entities.
        $outboxBeforeReimport = $conn->table('outbox_events')->count();
        $worksBefore = $conn->table('works')->count();
        $personsBefore = $conn->table('persons')->count();
        $narrationsBefore = $conn->table('hadith_narrations')->count();
        $topicsBefore = $conn->table('topics')->count();

        $report2 = $pipeline->execute($sourceVersion, $dbPath, ['chunk_size' => 50]);
        $this->assertContains($report2['state'], ['completed', 'completed_with_issues']);

        $this->assertSame($worksBefore, $conn->table('works')->count());
        $this->assertSame($personsBefore, $conn->table('persons')->count());
        $this->assertSame($narrationsBefore, $conn->table('hadith_narrations')->count());
        $this->assertSame($topicsBefore, $conn->table('topics')->count());
        $this->assertSame($outboxBeforeReimport, $conn->table('outbox_events')->count(), 'Idempotent re-import must not emit spurious outbox events.');

        // 4. No-reader auto-warm via ProjectionWorker (0 HTTP requests, 0 cache:warm).
        $worker = $this->app->make(ProjectionWorker::class);
        for ($i = 0; $i < 20; $i++) {
            if ($worker->runOnce(100) === 0) {
                break;
            }
        }

        $this->assertSame(0, $conn->table('outbox_events')->whereNull('processed_at')->count());

        // 5. Warm reads from Redis ReadModelStore execute ZERO SQL queries.
        $workId = (int) $conn->table('works')->orderBy('id')->value('id');
        $verifiedPersonId = (int) $conn->table('persons')->where('identity_state', 'verified')->orderBy('id')->value('id');
        $hadithId = (int) $conn->table('hadiths')->orderBy('id')->value('id');
        $topicId = (int) $conn->table('topics')->where('code', 'hk-2')->value('id');

        $store = $this->app->make(ReadModelStore::class);

        DB::connection('pgsql')->flushQueryLog();
        DB::connection('pgsql')->enableQueryLog();
        DB::connection('pgsql_direct')->flushQueryLog();
        DB::connection('pgsql_direct')->enableQueryLog();

        $workRead = $store->atomicReadFull('work', $workId, 'global', 'detail');
        $personRead = $store->atomicReadFull('person', $verifiedPersonId, 'global', 'detail');
        $hadithRead = $store->atomicReadFull('hadith', $hadithId, 'global', 'detail');
        $topicRead = $store->atomicReadFull('topic', $topicId, 'global', 'detail');

        $pgsqlQueries = count(DB::connection('pgsql')->getQueryLog());
        $directQueries = count(DB::connection('pgsql_direct')->getQueryLog());
        DB::connection('pgsql')->disableQueryLog();
        DB::connection('pgsql_direct')->disableQueryLog();

        $this->assertSame('HIT', $workRead->status);
        $this->assertSame('HIT', $personRead->status);
        $this->assertSame('HIT', $hadithRead->status);
        $this->assertSame('HIT', $topicRead->status);
        $this->assertSame(0, $pgsqlQueries + $directQueries, 'Warm reads from Redis must execute 0 SQL queries.');
    }

    private function createPartialAndQuarantineFixture(): string
    {
        $path = $this->tempDir.'/phase2-sample.db';
        $db = new SQLite3($path);

        $db->exec('CREATE TABLE books (id INTEGER PRIMARY KEY, name TEXT, author_no INTEGER, author_name TEXT, author_death_year INTEGER, city TEXT, dar TEXT, tabaa TEXT, tasnif_no INTEGER, tasnif TEXT, hadith_qty INTEGER)');
        $db->exec("INSERT INTO books VALUES (1, 'صحيح البخاري', 1, 'محمد بن إسماعيل البخاري', 256, 'دمشق', 'دار طوق النجاة', 'الأولى', 1, 'الصحاح', 2)");
        $db->exec("INSERT INTO books VALUES (2, 'كتاب مجهول المؤلف', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 0)");

        $db->exec('CREATE TABLE rawis (id INTEGER PRIMARY KEY, name TEXT, nickname TEXT, rank_no INTEGER, rank TEXT, tabaka TEXT, is_bukhari INTEGER, is_muslim INTEGER, has_ikhtilat INTEGER, has_tadlis INTEGER, riwaya_qty INTEGER, birth_year INTEGER, birth_year_raw TEXT, death_year INTEGER, death_year_raw TEXT, age_raw TEXT, profession TEXT, nasab TEXT, iqama TEXT, death_place TEXT, is_stub INTEGER)');
        $db->exec("INSERT INTO rawis VALUES (1, 'مالك بن أنس', 'أبو عبد الله', 1, 'ثقة ثبت', '7', 1, 1, 0, 0, 100, 93, '93', 179, '179', '86', NULL, NULL, 'المدينة', 'المدينة', 0)");
        $db->exec("INSERT INTO rawis VALUES (2, 'راوي مختصر', NULL, NULL, NULL, NULL, 0, 0, 0, 0, 1, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1)");

        $db->exec('CREATE TABLE alems (id INTEGER PRIMARY KEY, name TEXT, nickname TEXT, shuhra TEXT, laqab TEXT, tabaka TEXT, death_year INTEGER, rank_no INTEGER, rank TEXT, aqwal_qty INTEGER, notes TEXT)');
        $db->exec("INSERT INTO alems VALUES (10, 'أحمد بن حنبل', 'أبو عبد الله', 'أحمد', NULL, '10', 241, 1, 'إمام', 1, NULL)");

        $db->exec('CREATE TABLE hadiths (id INTEGER PRIMARY KEY, book_id INTEGER, no_inbook TEXT, page_no TEXT, type_no INTEGER, type TEXT, matn_no INTEGER, matn TEXT, group_id INTEGER, takhrij TEXT, taraf_nass TEXT, nass TEXT, matn_start INTEGER, matn_end INTEGER)');
        $db->exec("INSERT INTO hadiths VALUES (100, 1, '1', '1', 1, 'مرفوع', 1, 'صحيح', 500, NULL, 'إنما الأعمال', 'إنما الأعمال بالنيات', 0, 20)");
        $db->exec("INSERT INTO hadiths VALUES (101, 1, '2', '2', 2, 'قدسي', NULL, NULL, 501, NULL, 'حديث قدسي', 'قال الله تعالى أنا عند ظن عبدي بي', NULL, NULL)");
        // Bad offset (matn_end=999 > len) -> quarantined
        $db->exec("INSERT INTO hadiths VALUES (102, 1, '3', '3', 1, 'مرفوع', 1, 'صحيح', 502, NULL, 'نص قصير', 'نص قصير', 0, 999)");

        $db->exec('CREATE TABLE meaning_groups (id INTEGER PRIMARY KEY, taraf_id INTEGER, is_qudsi INTEGER, matn_no INTEGER, sahaba_qty INTEGER, repeat_qty INTEGER, nass TEXT)');
        $db->exec("INSERT INTO meaning_groups VALUES (500, 500, 0, 1, 1, 1, 'إنما الأعمال بالنيات')");
        $db->exec("INSERT INTO meaning_groups VALUES (501, 501, 1, NULL, 1, 1, 'قال الله تعالى أنا عند ظن عبدي بي')");
        // Orphan group (repeat_qty=3, 0 narrations) -> quarantined
        $db->exec("INSERT INTO meaning_groups VALUES (888, 888, 0, 1, 1, 3, 'مجموعة يتيمة')");

        $db->exec('CREATE TABLE topics (id INTEGER PRIMARY KEY, name TEXT, parent_id INTEGER, level INTEGER, lft INTEGER, rgt INTEGER, tree_id INTEGER, group_id INTEGER)');
        $db->exec("INSERT INTO topics VALUES (1, 'الإيمان', NULL, 0, 1, 4, 1, NULL)");
        $db->exec("INSERT INTO topics VALUES (2, 'النية', 1, 1, 2, 3, 1, 500)");
        // Cycle 10 <-> 11 -> quarantined
        $db->exec("INSERT INTO topics VALUES (10, 'دورة أ', 11, 1, 10, 13, 2, NULL)");
        $db->exec("INSERT INTO topics VALUES (11, 'دورة ب', 10, 2, 11, 12, 2, NULL)");

        $db->exec('CREATE TABLE aqwal (id INTEGER PRIMARY KEY, alem_id INTEGER, rawi_id INTEGER, qawl TEXT)');
        $db->exec("INSERT INTO aqwal VALUES (1, 10, 1, 'ثقة')");
        // Invalid rawi_id -> quarantined
        $db->exec("INSERT INTO aqwal VALUES (2, 10, 99999, 'ضعيف')");

        $db->close();

        return $path;
    }
}
