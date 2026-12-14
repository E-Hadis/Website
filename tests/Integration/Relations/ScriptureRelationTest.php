<?php

declare(strict_types=1);

namespace Tests\Integration\Relations;

use App\Services\Import\ImportPipeline;
use App\Services\Import\Quran\QuranCoreImporter;
use App\Services\Import\SourceRegistryService;
use App\Services\ReadModel\ProjectionWorker;
use App\Services\ReadModel\ReadModelStore;
use App\Services\Relations\ScriptureRelationService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use InvalidArgumentException;
use SQLite3;
use Tests\Integration\IntegrationTestCase;
use Tests\Integration\UsesCommittedDatabase;

class ScriptureRelationTest extends IntegrationTestCase
{
    use UsesCommittedDatabase;

    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();
        Redis::connection('cache')->flushdb();
        Redis::connection('state')->flushdb();

        $this->tempDir = sys_get_temp_dir().'/ehadis-scripture-rel-'.bin2hex(random_bytes(4));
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

    public function test_h1_h4_fixture_scope_isolation_bidirectional_warm_and_hadith_ayas_draft_import(): void
    {
        $quranPath = $this->createQuranFixture();
        $this->app->make(QuranCoreImporter::class)->importFromJsonFile($quranPath);

        $conn = DB::connection('pgsql_direct');
        $surah1Id = (int) $conn->table('quran_surahs')->where('number', 1)->value('id');
        $surah2Id = (int) $conn->table('quran_surahs')->where('number', 2)->value('id');
        $v11Id = (int) $conn->table('quran_verses')->where('surah_id', $surah1Id)->where('verse_number', 1)->value('id');
        $v12Id = (int) $conn->table('quran_verses')->where('surah_id', $surah1Id)->where('verse_number', 2)->value('id');
        $v21Id = (int) $conn->table('quran_verses')->where('surah_id', $surah2Id)->where('verse_number', 1)->value('id');

        // Create H1..H4 published hadiths (§12).
        $hadithIds = [];
        for ($i = 1; $i <= 4; $i++) {
            $hadithIds[$i] = (int) $conn->table('hadiths')->insertGetId([
                'public_id' => (string) Str::uuid(),
                'global_number' => 'EHD-TEST-000'.$i,
                'state' => 'published',
                'completeness' => 'complete',
            ]);
        }

        $service = $this->app->make(ScriptureRelationService::class);

        // H1 -> Fatiha surah only (surah_virtue)
        $h1RelIds = $service->attachToSurahs($hadithIds[1], null, [$surah1Id], 'surah_virtue');
        // H2 -> 1:1 verse only (quotes_verse)
        $h2RelIds = $service->attachToVerses($hadithIds[2], null, [$v11Id], 'quotes_verse');
        // H3 -> Fatiha surah + 1:1 + 1:2
        $service->attachToSurahs($hadithIds[3], null, [$surah1Id], 'explains_surah');
        $service->attachToVerses($hadithIds[3], null, [$v11Id, $v12Id], 'explains_verse');
        // H4 -> 2 surahs + 3 verses
        $service->attachToSurahs($hadithIds[4], null, [$surah1Id, $surah2Id], 'mentions_surah');
        $service->attachToVerses($hadithIds[4], null, [$v11Id, $v12Id, $v21Id], 'quotes_verse');

        // Idempotent re-attach returns SAME relation ID without duplicates.
        $this->assertSame($h1RelIds, $service->attachToSurahs($hadithIds[1], null, [$surah1Id], 'surah_virtue'));
        $this->assertSame($h2RelIds, $service->attachToVerses($hadithIds[2], null, [$v11Id], 'quotes_verse'));

        // Scope validation: surah-only type rejected on attachToVerses.
        $scopeRejected = false;
        try {
            $service->attachToVerses($hadithIds[1], null, [$v11Id], 'surah_virtue');
        } catch (InvalidArgumentException) {
            $scopeRejected = true;
        }
        $this->assertTrue($scopeRejected);

        // Negative DB CHECK: both hadith_id and narration_id NULL rejected.
        $checkRejected = false;
        try {
            $typeId = (int) $conn->table('scripture_relation_types')->where('code', 'surah_virtue')->value('id');
            $conn->table('hadith_surah_relations')->insert([
                'surah_id' => $surah1Id,
                'hadith_id' => null,
                'narration_id' => null,
                'relation_type_id' => $typeId,
                'review_state' => 'draft',
            ]);
        } catch (QueryException) {
            $checkRejected = true;
        }
        $this->assertTrue($checkRejected);

        // Symmetric verse_relation normalizes (from < to).
        $vr1 = $service->attachVerseRelation($v12Id, $v11Id, 'parallel_narrative');
        $vr2 = $service->attachVerseRelation($v11Id, $v12Id, 'parallel_narrative');
        $this->assertSame($vr1, $vr2);

        // Warm projections via ProjectionWorker (no HTTP requests).
        $worker = $this->app->make(ProjectionWorker::class);
        for ($i = 0; $i < 25; $i++) {
            if ($worker->runOnce(100) === 0) {
                break;
            }
        }

        $store = $this->app->make(ReadModelStore::class);
        $surah1Rel = $store->atomicReadFull('quran_surah', $surah1Id, 'global', 'related_hadiths');
        $v12RelBefore = $store->atomicReadFull('quran_verse', $v12Id, 'global', 'relations');
        $h4Rel = $store->atomicReadFull('hadith', $hadithIds[4], 'global', 'relations');

        $this->assertSame('HIT', $surah1Rel->status);
        $this->assertSame('HIT', $v12RelBefore->status);
        $this->assertSame('HIT', $h4Rel->status);

        /** @var array<string, mixed> $surahBody */
        $surahBody = json_decode((string) $surah1Rel->body, true, 512, JSON_THROW_ON_ERROR);
        // direct_surah has H1, H3, H4 (3 rows); from_verses has H2, H3(x2), H4(x2) (5 rows) — strictly separated!
        $this->assertCount(3, $surahBody['direct_surah']);
        $this->assertCount(5, $surahBody['from_verses']);

        // Surah-level change MUST NOT invalidate verse 1:2 direct relation ETag (§12).
        $v12EtagBefore = $v12RelBefore->etag;
        $service->attachToSurahs($hadithIds[2], null, [$surah1Id], 'mentions_surah');
        for ($i = 0; $i < 10; $i++) {
            if ($worker->runOnce(100) === 0) {
                break;
            }
        }
        $v12RelAfter = $store->atomicReadFull('quran_verse', $v12Id, 'global', 'relations');
        $this->assertSame($v12EtagBefore, $v12RelAfter->etag);

        // Hadith-KG hadith_ayas imports ONLY as draft quotes_verse candidate (§4.5.0).
        $sqlitePath = $this->createHadithAyasSqlite();
        $reg = $this->app->make(SourceRegistryService::class)->register(
            sourceKey: 'hadith-kg',
            externalVersion: 'ayas-v1',
            sha256: hash_file('sha256', $sqlitePath) ?: str_repeat('a', 64),
            rawUri: $sqlitePath,
            manifest: ['offset_convention' => ['detected' => 'unicode_codepoints']],
        );
        $pipeline = $this->app->make(ImportPipeline::class);
        foreach (['books', 'hadiths', 'hadith_ayas'] as $step) {
            $pipeline->execute($reg['source_version'], $sqlitePath, ['step' => $step, 'chunk_size' => 10]);
        }

        $narrationId = (int) $conn->table('import_mappings')
            ->where('source_table', 'hadiths')->where('target_type', 'narration')->where('external_id', '300')
            ->value('target_id');
        $candidate = $conn->table('hadith_verse_relations as hvr')
            ->join('scripture_relation_types as srt', 'srt.id', '=', 'hvr.relation_type_id')
            ->where('hvr.narration_id', $narrationId)
            ->first(['srt.code', 'hvr.review_state', 'hvr.verse_id']);
        $this->assertNotNull($candidate);
        $this->assertSame('quotes_verse', $candidate->code);
        $this->assertSame('draft', $candidate->review_state);
        $this->assertSame($v11Id, (int) $candidate->verse_id);
    }

    private function createQuranFixture(): string
    {
        $path = $this->tempDir.'/quran.json';
        file_put_contents($path, json_encode([
            'surahs' => [
                [
                    'number' => 1,
                    'canonical_verse_count' => 2,
                    'revelation_type' => 'meccan',
                    'name_ar' => 'الفاتحة',
                    'verses' => [
                        ['number' => 1, 'exact_text' => 'بِسْمِ اللَّهِ الرَّحْمَٰنِ الرَّحِيمِ'],
                        ['number' => 2, 'exact_text' => 'الْحَمْدُ لِلَّهِ رَبِّ الْعَالَمِينَ'],
                    ],
                ],
                [
                    'number' => 2,
                    'canonical_verse_count' => 1,
                    'revelation_type' => 'medinan',
                    'name_ar' => 'البقرة',
                    'verses' => [
                        ['number' => 1, 'exact_text' => 'الم'],
                    ],
                ],
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        return $path;
    }

    private function createHadithAyasSqlite(): string
    {
        $path = $this->tempDir.'/ayas.db';
        $db = new SQLite3($path);
        $db->exec('CREATE TABLE books (id INTEGER PRIMARY KEY, name TEXT, author_no INTEGER, author_name TEXT, author_death_year INTEGER, city TEXT, dar TEXT, tabaa TEXT, tasnif_no INTEGER, tasnif TEXT, hadith_qty INTEGER)');
        $db->exec("INSERT INTO books VALUES (1, 'صحيح البخاري', 1, 'البخاري', 256, NULL, NULL, NULL, 1, 'الصحاح', 1)");
        $db->exec('CREATE TABLE hadiths (id INTEGER PRIMARY KEY, book_id INTEGER, no_inbook TEXT, page_no TEXT, type_no INTEGER, type TEXT, matn_no INTEGER, matn TEXT, group_id INTEGER, takhrij TEXT, taraf_nass TEXT, nass TEXT, matn_start INTEGER, matn_end INTEGER)');
        $nass = 'قال رسول الله بسم الله الرحمن الرحيم في أول الكتاب';
        $start = mb_strpos($nass, 'بسم الله الرحمن الرحيم', 0, 'UTF-8');
        $end = $start + mb_strlen('بسم الله الرحمن الرحيم', 'UTF-8');
        $db->exec("INSERT INTO hadiths VALUES (300, 1, '1', '1', 1, 'مرفوع', 1, 'صحيح', NULL, NULL, 'بسم الله', '{$nass}', 0, 14)");
        $db->exec('CREATE TABLE hadith_ayas (hadith_id INTEGER, seq INTEGER, start INTEGER, "end" INTEGER)');
        $db->exec("INSERT INTO hadith_ayas VALUES (300, 0, {$start}, {$end})");
        $db->close();

        return $path;
    }
}
