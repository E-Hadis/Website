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

class GradingAndEvaluationImportTest extends IntegrationTestCase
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

        $this->tempDir = sys_get_temp_dir().'/ehadis-grading-eval-test-'.bin2hex(random_bytes(4));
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

    public function test_gradings_classifications_evaluations_and_no_reader_warm(): void
    {
        $dbPath = $this->createFixtureSqlite();

        $registry = $this->app->make(SourceRegistryService::class);
        $reg = $registry->register(
            sourceKey: 'hadith-kg',
            externalVersion: 'v1.0-grading-test',
            sha256: hash_file('sha256', $dbPath) ?: str_repeat('b', 64),
            rawUri: $dbPath,
            manifest: ['offset_convention' => ['detected' => 'unicode_codepoints']],
        );
        $sourceVersion = $reg['source_version'];

        $pipeline = $this->app->make(ImportPipeline::class);
        foreach (['books', 'rawis', 'alems', 'hadiths', 'meaning_groups', 'gradings', 'evaluations'] as $step) {
            $pipeline->execute($sourceVersion, $dbPath, ['step' => $step, 'chunk_size' => 10]);
        }

        // 1. Missing grade must NOT fabricate daif: hadith 100 has 'صحيح', hadith 101 has NULL (missing), hadith 102 has unknown term -> 2 gradings total.
        $this->assertSame(2, DB::connection('pgsql_direct')->table('hadith_gradings')->count());
        $this->assertSame(3, DB::connection('pgsql_direct')->table('hadith_classifications')->count());

        $narration100Id = (int) DB::connection('pgsql_direct')->table('import_mappings')
            ->where('source_table', 'hadiths')->where('target_type', 'narration')->where('external_id', '100')
            ->value('target_id');
        $narration101Id = (int) DB::connection('pgsql_direct')->table('import_mappings')
            ->where('source_table', 'hadiths')->where('target_type', 'narration')->where('external_id', '101')
            ->value('target_id');
        $narration102Id = (int) DB::connection('pgsql_direct')->table('import_mappings')
            ->where('source_table', 'hadiths')->where('target_type', 'narration')->where('external_id', '102')
            ->value('target_id');

        // Narration 101 has NO grading row (missing != daif).
        $this->assertSame(0, DB::connection('pgsql_direct')->table('hadith_gradings')->where('narration_id', $narration101Id)->count());

        // Narration 102 unknown Arabic term maps to 'other' with original_statement preserved, NEVER fabricated daif/sahih.
        $grading102 = DB::connection('pgsql_direct')->table('hadith_gradings as hg')
            ->join('grade_terms as gt', 'gt.id', '=', 'hg.grade_term_id')
            ->where('hg.narration_id', $narration102Id)
            ->first(['gt.code', 'hg.original_statement', 'hg.citation_id', 'hg.review_state']);
        $this->assertNotNull($grading102);
        $this->assertSame('other', $grading102->code);
        $this->assertSame('غريب جداً', $grading102->original_statement);
        $this->assertNull($grading102->citation_id);
        $this->assertSame('imported_unverified_citation', $grading102->review_state);

        // 2. Conflicting gradings from 2 distinct scholars preserved side-by-side on narration 100.
        $scholarAId = (int) DB::connection('pgsql_direct')->table('import_mappings')
            ->where('source_table', 'alems')->where('target_type', 'person')->where('external_id', '10')
            ->value('target_id');
        $scholarBId = (int) DB::connection('pgsql_direct')->table('import_mappings')
            ->where('source_table', 'alems')->where('target_type', 'person')->where('external_id', '11')
            ->value('target_id');
        $sahihTermId = (int) DB::connection('pgsql_direct')->table('grade_terms')->where('code', 'sahih')->value('id');
        $daifTermId = (int) DB::connection('pgsql_direct')->table('grade_terms')->where('code', 'daif')->value('id');

        DB::connection('pgsql_direct')->table('hadith_gradings')->insert([
            [
                'narration_id' => $narration100Id,
                'scholar_id' => $scholarAId,
                'grade_term_id' => $sahihTermId,
                'original_statement' => 'صحيح الإسناد',
                'review_state' => 'disputed',
            ],
            [
                'narration_id' => $narration100Id,
                'scholar_id' => $scholarBId,
                'grade_term_id' => $daifTermId,
                'original_statement' => 'ضعيف من هذا الوجه',
                'review_state' => 'disputed',
            ],
        ]);

        // 3. Narrator evaluations: 2 valid aqwal imported, 1 invalid rawi_id=99999 quarantined.
        $this->assertSame(2, DB::connection('pgsql_direct')->table('narrator_evaluations')->count());
        $this->assertSame(1, DB::connection('pgsql_direct')->table('import_issues')->where('code', 'narrator_mapping_missing')->count());

        $rawi1PersonId = (int) DB::connection('pgsql_direct')->table('import_mappings')
            ->where('source_table', 'rawis')->where('target_type', 'person')->where('external_id', '1')
            ->value('target_id');

        $evalRows = DB::connection('pgsql_direct')->table('narrator_evaluations')
            ->where('narrator_id', $rawi1PersonId)
            ->orderBy('id')
            ->get();
        $this->assertCount(2, $evalRows);
        $this->assertNull($evalRows[0]->citation_id);
        $this->assertSame('imported_unverified_citation', $evalRows[0]->review_state);

        // 4. No-reader auto-warm via ProjectionWorker -> Redis HIT for hadith (both known & unknown grading_status) and person (evaluations).
        $worker = $this->app->make(ProjectionWorker::class);
        for ($i = 0; $i < 15; $i++) {
            $processed = $worker->runOnce(50);
            if ($processed === 0) {
                break;
            }
        }

        $store = $this->app->make(ReadModelStore::class);

        $hadith100Id = (int) DB::connection('pgsql_direct')->table('hadith_group_members')
            ->where('narration_id', $narration100Id)->value('hadith_id');
        $hadith101Id = (int) DB::connection('pgsql_direct')->table('hadith_group_members')
            ->where('narration_id', $narration101Id)->value('hadith_id');

        $read100 = $store->atomicReadFull('hadith', $hadith100Id, 'global', 'detail');
        $this->assertSame('HIT', $read100->status);
        /** @var array<string, mixed> $body100 */
        $body100 = json_decode((string) $read100->body, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('known', $body100['grading_status']);
        $this->assertCount(3, $body100['gradings']);
        $gradeCodes100 = array_column($body100['gradings'], 'grade_code');
        $this->assertContains('sahih', $gradeCodes100);
        $this->assertContains('daif', $gradeCodes100);

        $read101 = $store->atomicReadFull('hadith', $hadith101Id, 'global', 'detail');
        $this->assertSame('HIT', $read101->status);
        /** @var array<string, mixed> $body101 */
        $body101 = json_decode((string) $read101->body, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('unknown', $body101['grading_status']);
        $this->assertSame([], $body101['gradings']);

        $readPerson = $store->atomicReadFull('person', $rawi1PersonId, 'global', 'detail');
        $this->assertSame('HIT', $readPerson->status);
        /** @var array<string, mixed> $personBody */
        $personBody = json_decode((string) $readPerson->body, true, 512, JSON_THROW_ON_ERROR);
        $this->assertCount(2, $personBody['evaluations']);
        $this->assertArrayNotHasKey('trust_score', $personBody);

        // 5. Idempotent re-import produces zero duplicates.
        $pipeline->execute($sourceVersion, $dbPath, ['step' => 'gradings', 'chunk_size' => 10]);
        $pipeline->execute($sourceVersion, $dbPath, ['step' => 'evaluations', 'chunk_size' => 10]);
        $this->assertSame(4, DB::connection('pgsql_direct')->table('hadith_gradings')->count());
        $this->assertSame(2, DB::connection('pgsql_direct')->table('narrator_evaluations')->count());
    }

    public function test_num_nonnulls_check_rejects_zero_or_multiple_targets(): void
    {
        $dbPath = $this->createFixtureSqlite();
        $registry = $this->app->make(SourceRegistryService::class);
        $reg = $registry->register(
            sourceKey: 'hadith-kg',
            externalVersion: 'v1.0-check-test',
            sha256: hash_file('sha256', $dbPath) ?: str_repeat('c', 64),
            rawUri: $dbPath,
            manifest: ['offset_convention' => ['detected' => 'unicode_codepoints']],
        );
        $sourceVersion = $reg['source_version'];

        $pipeline = $this->app->make(ImportPipeline::class);
        foreach (['books', 'hadiths', 'gradings'] as $step) {
            $pipeline->execute($sourceVersion, $dbPath, ['step' => $step, 'chunk_size' => 10]);
        }

        $hadithId = (int) DB::connection('pgsql_direct')->table('hadiths')->value('id');
        $narrationId = (int) DB::connection('pgsql_direct')->table('hadith_narrations')->value('id');
        $gradeTermId = (int) DB::connection('pgsql_direct')->table('grade_terms')->where('code', 'sahih')->value('id');

        // Zero targets -> rejected.
        $zeroRejected = false;
        try {
            DB::connection('pgsql_direct')->table('hadith_gradings')->insert([
                'hadith_id' => null,
                'narration_id' => null,
                'hadith_text_id' => null,
                'grade_term_id' => $gradeTermId,
                'review_state' => 'draft',
            ]);
        } catch (QueryException) {
            $zeroRejected = true;
        }
        $this->assertTrue($zeroRejected, 'hadith_gradings with 0 targets must fail CHECK num_nonnulls=1');

        // Two targets -> rejected.
        $multiRejected = false;
        try {
            DB::connection('pgsql_direct')->table('hadith_gradings')->insert([
                'hadith_id' => $hadithId,
                'narration_id' => $narrationId,
                'hadith_text_id' => null,
                'grade_term_id' => $gradeTermId,
                'review_state' => 'draft',
            ]);
        } catch (QueryException) {
            $multiRejected = true;
        }
        $this->assertTrue($multiRejected, 'hadith_gradings with 2 targets must fail CHECK num_nonnulls=1');
    }

    private function createFixtureSqlite(): string
    {
        $path = $this->tempDir.'/fixture.db';
        $db = new SQLite3($path);

        $db->exec('CREATE TABLE books (id INTEGER PRIMARY KEY, name TEXT, author_no INTEGER, author_name TEXT, author_death_year INTEGER, city TEXT, dar TEXT, tabaa TEXT, tasnif_no INTEGER, tasnif TEXT, hadith_qty INTEGER)');
        $db->exec("INSERT INTO books VALUES (1, 'صحيح البخاري', 1, 'محمد بن إسماعيل البخاري', 256, 'دمشق', 'دار طوق النجاة', 'الأولى', 1, 'الصحاح', 3)");

        $db->exec('CREATE TABLE rawis (id INTEGER PRIMARY KEY, name TEXT, nickname TEXT, rank_no INTEGER, rank TEXT, tabaka TEXT, is_bukhari INTEGER, is_muslim INTEGER, has_ikhtilat INTEGER, has_tadlis INTEGER, riwaya_qty INTEGER, birth_year INTEGER, birth_year_raw TEXT, death_year INTEGER, death_year_raw TEXT, age_raw TEXT, profession TEXT, nasab TEXT, iqama TEXT, death_place TEXT, is_stub INTEGER)');
        $db->exec("INSERT INTO rawis VALUES (1, 'مالك بن أنس', 'أبو عبد الله', 1, 'ثقة ثبت', '7', 1, 1, 0, 0, 100, 93, '93', 179, '179', '86', NULL, NULL, 'المدينة', 'المدينة', 0)");

        $db->exec('CREATE TABLE alems (id INTEGER PRIMARY KEY, name TEXT, nickname TEXT, shuhra TEXT, laqab TEXT, tabaka TEXT, death_year INTEGER, rank_no INTEGER, rank TEXT, aqwal_qty INTEGER, notes TEXT)');
        $db->exec("INSERT INTO alems VALUES (10, 'أحمد بن حنبل', 'أبو عبد الله', 'أحمد', NULL, '10', 241, 1, 'إمام', 2, NULL)");
        $db->exec("INSERT INTO alems VALUES (11, 'يحيى بن معين', 'أبو زكريا', 'ابن معين', NULL, '10', 233, 1, 'إمام', 1, NULL)");

        $db->exec('CREATE TABLE hadiths (id INTEGER PRIMARY KEY, book_id INTEGER, no_inbook TEXT, page_no TEXT, type_no INTEGER, type TEXT, matn_no INTEGER, matn TEXT, group_id INTEGER, takhrij TEXT, taraf_nass TEXT, nass TEXT, matn_start INTEGER, matn_end INTEGER)');
        $db->exec("INSERT INTO hadiths VALUES (100, 1, '1', '1', 1, 'مرفوع', 1, 'صحيح', 500, NULL, 'إنما الأعمال', 'حدثنا الحميدي قال إنما الأعمال بالنيات', 18, 38)");
        $db->exec("INSERT INTO hadiths VALUES (101, 1, '2', '2', 2, 'قدسي', NULL, NULL, 501, NULL, 'أنا عند ظن', 'قال الله تعالى أنا عند ظن عبدي بي', NULL, NULL)");
        $db->exec("INSERT INTO hadiths VALUES (102, 1, '3', '3', 3, 'موقوف', 9, 'غريب جداً', 502, NULL, 'موقوف', 'عن عمر قال كلام موقوف', 11, 21)");

        $db->exec('CREATE TABLE meaning_groups (id INTEGER PRIMARY KEY, taraf_id INTEGER, is_qudsi INTEGER, matn_no INTEGER, sahaba_qty INTEGER, repeat_qty INTEGER, nass TEXT)');
        $db->exec("INSERT INTO meaning_groups VALUES (500, 500, 0, 1, 1, 1, 'إنما الأعمال بالنيات')");
        $db->exec("INSERT INTO meaning_groups VALUES (501, 501, 1, NULL, 1, 1, 'أنا عند ظن عبدي بي')");
        $db->exec("INSERT INTO meaning_groups VALUES (502, 502, 0, 9, 1, 1, 'كلام موقوف')");

        $db->exec('CREATE TABLE aqwal (id INTEGER PRIMARY KEY, alem_id INTEGER, rawi_id INTEGER, qawl TEXT)');
        $db->exec("INSERT INTO aqwal VALUES (1, 10, 1, 'ثقة')");
        $db->exec("INSERT INTO aqwal VALUES (2, 11, 1, 'من أثبت الناس في الزهري')");
        $db->exec("INSERT INTO aqwal VALUES (3, 10, 99999, 'ضعيف')");

        $db->close();

        return $path;
    }
}
