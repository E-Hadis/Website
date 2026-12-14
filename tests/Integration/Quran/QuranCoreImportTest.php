<?php

declare(strict_types=1);

namespace Tests\Integration\Quran;

use App\Services\Import\Quran\QuranCoreImporter;
use App\Services\ReadModel\ProjectionWorker;
use App\Services\ReadModel\ReadModelStore;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Integration\IntegrationTestCase;
use Tests\Integration\UsesCommittedDatabase;

class QuranCoreImportTest extends IntegrationTestCase
{
    use UsesCommittedDatabase;

    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();
        Redis::connection('cache')->flushdb();
        Redis::connection('state')->flushdb();

        $this->tempDir = sys_get_temp_dir().'/ehadis-quran-core-'.bin2hex(random_bytes(4));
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

    public function test_quran_core_import_100_locales_alternate_refs_constraints_and_no_reader_warm(): void
    {
        $jsonPath = $this->createFatihaJson();
        $sha = (string) hash_file('sha256', $jsonPath);

        $importer = $this->app->make(QuranCoreImporter::class);

        // 1. Checksum mismatch must be rejected before any write.
        $mismatchRejected = false;
        try {
            $importer->importFromJsonFile($jsonPath, ['expected_sha256' => str_repeat('0', 64)]);
        } catch (RuntimeException) {
            $mismatchRejected = true;
        }
        $this->assertTrue($mismatchRejected);
        $this->assertSame(0, DB::connection('pgsql_direct')->table('quran_surahs')->count());

        // 2. Valid import succeeds with attribution and verbatim exact_text.
        $summary = $importer->importFromJsonFile($jsonPath, ['expected_sha256' => $sha]);
        $this->assertSame(2, $summary['surahs']);
        $this->assertSame(7, $summary['verses']);
        $this->assertSame(7, $summary['verse_texts']);

        $conn = DB::connection('pgsql_direct');
        $fatihaId = (int) $conn->table('quran_surahs')->where('number', 1)->value('id');
        $this->assertGreaterThan(0, $conn->table('attribution_records')->count());

        // Exact text untouched while normalized_search_text stripped diacritics.
        $v1 = $conn->table('quran_verse_texts as qvt')
            ->join('quran_verses as qv', 'qv.id', '=', 'qvt.verse_id')
            ->where('qv.surah_id', $fatihaId)
            ->where('qv.verse_number', 1)
            ->first(['qvt.exact_text', 'qvt.normalized_search_text', 'qvt.checksum']);
        $this->assertNotNull($v1);
        $this->assertStringContainsString('بِسْمِ', (string) $v1->exact_text);
        $this->assertStringNotContainsString('ِ', (string) $v1->normalized_search_text);
        $this->assertSame(hash('sha256', (string) $v1->exact_text), (string) $v1->checksum);

        // 3. Add 100 locales for Fatiha surah names without DDL; quran_verses stays 7.
        $localeRows = [];
        for ($i = 1; $i <= 100; $i++) {
            $localeRows[] = [
                'code' => 'l'.str_pad((string) $i, 2, '0', STR_PAD_LEFT).'-test',
                'name' => 'Locale '.$i,
                'direction' => 'ltr',
                'enabled' => true,
            ];
        }
        $conn->table('locales')->insert($localeRows);
        $localeIds = $conn->table('locales')->where('code', 'like', 'l%-test')->pluck('id')->all();
        $nameRows = [];
        foreach ($localeIds as $idx => $lid) {
            $nameRows[] = [
                'surah_id' => $fatihaId,
                'locale_id' => (int) $lid,
                'name' => 'Al-Fatiha #'.($idx + 1),
                'name_kind' => 'primary',
            ];
        }
        $conn->table('quran_surah_names')->insert($nameRows);

        $this->assertSame(101, $conn->table('quran_surah_names')->where('surah_id', $fatihaId)->where('name_kind', 'primary')->count());
        $this->assertSame(7, $conn->table('quran_verses')->where('surah_id', $fatihaId)->count());

        // 4. Negative constraints:
        // (a) Second primary name for same (surah_id, locale_id) rejected by partial UNIQUE.
        $arLocaleId = (int) $conn->table('locales')->where('code', 'ar')->value('id');
        $dupPrimaryRejected = false;
        try {
            $conn->table('quran_surah_names')->insert([
                'surah_id' => $fatihaId,
                'locale_id' => $arLocaleId,
                'name' => 'فاتحة الكتاب',
                'name_kind' => 'primary',
            ]);
        } catch (QueryException) {
            $dupPrimaryRejected = true;
        }
        $this->assertTrue($dupPrimaryRejected);

        // (b) Surah number = 115 rejected by CHECK (1..114).
        $badSurahRejected = false;
        try {
            $conn->table('quran_surahs')->insert([
                'public_id' => (string) Str::uuid(),
                'number' => 115,
                'canonical_verse_count' => 1,
            ]);
        } catch (QueryException) {
            $badSurahRejected = true;
        }
        $this->assertTrue($badSurahRejected);

        // (c) Description with both short_text and long_text NULL rejected by CHECK.
        $citationId = (int) $conn->table('source_citations')->insertGetId([
            'locator' => 'Test citation',
        ]);
        $emptyDescRejected = false;
        try {
            $conn->table('quran_surah_descriptions')->insert([
                'surah_id' => $fatihaId,
                'locale_id' => $arLocaleId,
                'short_text' => null,
                'long_text' => null,
                'citation_id' => $citationId,
                'revision' => 1,
                'review_state' => 'verified',
            ]);
        } catch (QueryException) {
            $emptyDescRejected = true;
        }
        $this->assertTrue($emptyDescRejected);

        // 5. Alternate numbering scheme 1:N segments do NOT duplicate canonical quran_verses.
        $altSchemeId = (int) $conn->table('quran_numbering_schemes')->insertGetId([
            'code' => 'warsh_madani',
            'label' => 'Warsh Madani',
        ]);
        $altRefId = (int) $conn->table('quran_alternate_verse_refs')->insertGetId([
            'numbering_scheme_id' => $altSchemeId,
            'surah_id' => $fatihaId,
            'external_verse_number' => '6-7',
        ]);
        $v6TextId = (int) $conn->table('quran_verse_texts as qvt')
            ->join('quran_verses as qv', 'qv.id', '=', 'qvt.verse_id')
            ->where('qv.surah_id', $fatihaId)->where('qv.verse_number', 6)->value('qvt.id');
        $v7TextId = (int) $conn->table('quran_verse_texts as qvt')
            ->join('quran_verses as qv', 'qv.id', '=', 'qvt.verse_id')
            ->where('qv.surah_id', $fatihaId)->where('qv.verse_number', 7)->value('qvt.id');

        $conn->table('quran_verse_ref_segments')->insert([
            ['alternate_ref_id' => $altRefId, 'verse_text_id' => $v6TextId, 'ordinal' => 1],
            ['alternate_ref_id' => $altRefId, 'verse_text_id' => $v7TextId, 'ordinal' => 2],
        ]);
        $this->assertSame(7, $conn->table('quran_verses')->where('surah_id', $fatihaId)->count());

        // 6. No-reader auto-warm via ProjectionWorker -> Redis HIT for Fatiha surah detail.
        $worker = $this->app->make(ProjectionWorker::class);
        for ($i = 0; $i < 20; $i++) {
            if ($worker->runOnce(100) === 0) {
                break;
            }
        }

        $store = $this->app->make(ReadModelStore::class);
        $read = $store->atomicReadFull('quran_surah', $fatihaId, 'global', 'detail');
        $this->assertSame('HIT', $read->status);
        /** @var array<string, mixed> $body */
        $body = json_decode((string) $read->body, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(1, $body['number']);
        $this->assertSame(7, $body['canonical_verse_count']);
        $this->assertCount(7, $body['verses']);
        $this->assertCount(101, $body['names']);
    }

    private function createFatihaJson(): string
    {
        $path = $this->tempDir.'/fatiha.json';
        $data = [
            'surahs' => [
                [
                    'number' => 1,
                    'canonical_verse_count' => 7,
                    'revelation_type' => 'meccan',
                    'name_ar' => 'الفاتحة',
                    'verses' => [
                        ['number' => 1, 'exact_text' => 'بِسْمِ اللَّهِ الرَّحْمَٰنِ الرَّحِيمِ'],
                        ['number' => 2, 'exact_text' => 'الْحَمْدُ لِلَّهِ رَبِّ الْعَالَمِينَ'],
                        ['number' => 3, 'exact_text' => 'الرَّحْمَٰنِ الرَّحِيمِ'],
                        ['number' => 4, 'exact_text' => 'مَالِكِ يَوْمِ الدِّينِ'],
                        ['number' => 5, 'exact_text' => 'إِيَّاكَ نَعْبُدُ وَإِيَّاكَ نَسْتَعِينُ'],
                        ['number' => 6, 'exact_text' => 'اهْدِنَا الصِّرَاطَ الْمُسْتَقِيمَ'],
                        ['number' => 7, 'exact_text' => 'صِرَاطَ الَّذِينَ أَنْعَمْتَ عَلَيْهِمْ غَيْرِ الْمَغْضُوبِ عَلَيْهِمْ وَلَا الضَّالِّينَ'],
                    ],
                ],
                [
                    'number' => 114,
                    'canonical_verse_count' => 6,
                    'revelation_type' => null,
                    'name_ar' => 'الناس',
                    'verses' => [],
                ],
            ],
        ];
        file_put_contents($path, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        return $path;
    }
}
