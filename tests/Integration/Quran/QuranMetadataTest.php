<?php

declare(strict_types=1);

namespace Tests\Integration\Quran;

use App\Services\Import\Quran\QuranCoreImporter;
use App\Services\Import\Quran\QuranMetadataImporter;
use App\Services\ReadModel\ProjectionWorker;
use App\Services\ReadModel\ReadModelStore;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use RuntimeException;
use Tests\Integration\IntegrationTestCase;
use Tests\Integration\UsesCommittedDatabase;

class QuranMetadataTest extends IntegrationTestCase
{
    use UsesCommittedDatabase;

    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();
        Redis::connection('cache')->flushdb();
        Redis::connection('state')->flushdb();

        $this->tempDir = sys_get_temp_dir().'/ehadis-quran-meta-'.bin2hex(random_bytes(4));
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

    public function test_quran_metadata_chronologies_composite_fk_mid_verse_segments_and_no_reader_warm(): void
    {
        $v1Path = $this->createFatihaJson('uthmani');
        $v2Path = $this->createFatihaJson('simple');

        $coreImporter = $this->app->make(QuranCoreImporter::class);
        $v1Summary = $coreImporter->importFromJsonFile($v1Path, ['script' => 'uthmani', 'riwaya' => 'hafs']);
        $v2Summary = $coreImporter->importFromJsonFile($v2Path, ['script' => 'simple', 'riwaya' => 'hafs', 'external_version' => 'v1.2']);

        $conn = DB::connection('pgsql_direct');
        $fatihaId = (int) $conn->table('quran_surahs')->where('number', 1)->value('id');
        $v1Verse1TextId = (int) $conn->table('quran_verse_texts')
            ->where('version_id', $v1Summary['text_version_id'])
            ->orderBy('id')
            ->value('id');
        $v2Verse1TextId = (int) $conn->table('quran_verse_texts')
            ->where('version_id', $v2Summary['text_version_id'])
            ->orderBy('id')
            ->value('id');
        $verse7Id = (int) $conn->table('quran_verses')->where('surah_id', $fatihaId)->where('verse_number', 7)->value('id');

        $metaImporter = $this->app->make(QuranMetadataImporter::class);

        // 1. Canonical count mismatch must fail.
        $countMismatchRejected = false;
        try {
            $metaImporter->import([
                'surah_counts' => [
                    ['surah_number' => 1, 'numbering_scheme_code' => 'hafs_kufi_canonical', 'verse_count' => 8],
                ],
            ]);
        } catch (RuntimeException) {
            $countMismatchRejected = true;
        }
        $this->assertTrue($countMismatchRejected);

        // 2. Valid metadata import: 2 revelation schemes, surah count, layout + mid-verse split segments, sajdah marker.
        $res = $metaImporter->import([
            'revelation_schemes' => [
                [
                    'code' => 'tanzil_traditional',
                    'title' => 'Tanzil Traditional Chronology',
                    'surahs' => [
                        ['surah_number' => 1, 'revelation_order' => 5, 'revelation_type' => 'meccan'],
                    ],
                ],
                [
                    'code' => 'classical_alt_chronology',
                    'title' => 'Classical Alternative View',
                    'surahs' => [
                        ['surah_number' => 1, 'revelation_order' => 1, 'revelation_type' => 'meccan'],
                    ],
                ],
            ],
            'surah_counts' => [
                ['surah_number' => 1, 'numbering_scheme_code' => 'hafs_kufi_canonical', 'verse_count' => 7],
            ],
            'layouts' => [
                [
                    'code' => 'medina_1421h_604p',
                    'text_version_id' => $v1Summary['text_version_id'],
                    'divisions' => [
                        [
                            'type' => 'page',
                            'number' => 1,
                            'segments' => [
                                [
                                    'verse_text_id' => $v1Verse1TextId,
                                    'ordinal' => 0,
                                    'start_offset' => 0,
                                    'end_offset' => 10,
                                    'offset_convention' => 'unicode_codepoint',
                                ],
                                [
                                    'verse_text_id' => $v1Verse1TextId,
                                    'ordinal' => 1,
                                    'start_offset' => 10,
                                    'end_offset' => 20,
                                    'offset_convention' => 'unicode_codepoint',
                                ],
                            ],
                        ],
                    ],
                ],
            ],
            'sajdah_markers' => [
                ['verse_id' => $verse7Id, 'classification' => 'recommended'],
            ],
        ]);

        $this->assertSame(2, $res['revelation_schemes']);
        $this->assertSame(2, $res['surah_revelations']);
        $this->assertSame(2, $res['segments']);
        // Surah-level revelation must NEVER auto-copy into verse-level revelations (§4.5.3).
        $this->assertSame(0, $conn->table('quran_verse_revelations')->count());

        // 3. Corpus statistics with unknown word_count = NULL accepted (§4.5.3).
        $numSchemeId = (int) $conn->table('quran_numbering_schemes')->where('code', 'hafs_kufi_canonical')->value('id');
        $conn->table('quran_corpus_statistics')->insert([
            'text_version_id' => $v1Summary['text_version_id'],
            'numbering_scheme_id' => $numSchemeId,
            'revision' => 1,
            'surah_count' => 114,
            'verse_count' => 6236,
            'word_count' => null,
            'letter_count' => null,
            'counting_method' => 'tanzil_exact_v1',
        ]);
        $this->assertSame(1, $conn->table('quran_corpus_statistics')->whereNull('word_count')->count());

        // 4. Negative composite FK: attaching v2 (simple) verse_text into v1 (uthmani) layout division MUST be rejected by DB.
        $layoutId = (int) $conn->table('quran_mushaf_layouts')->where('code', 'medina_1421h_604p')->value('id');
        $divisionId = (int) $conn->table('quran_divisions')->where('layout_id', $layoutId)->value('id');

        $mismatchVersionRejected = false;
        try {
            $conn->table('quran_division_segments')->insert([
                'division_id' => $divisionId,
                'layout_id' => $layoutId,
                'text_version_id' => $v1Summary['text_version_id'],
                'verse_text_id' => $v2Verse1TextId, // belongs to v2, NOT v1!
                'ordinal' => 99,
            ]);
        } catch (QueryException) {
            $mismatchVersionRejected = true;
        }
        $this->assertTrue($mismatchVersionRejected, 'Composite FK must reject verse_text_id from a different text_version.');

        // 5. No-reader auto-warm -> Redis HIT for global quran_metadata dictionary with 0 SQL warm read.
        $worker = $this->app->make(ProjectionWorker::class);
        for ($i = 0; $i < 20; $i++) {
            if ($worker->runOnce(100) === 0) {
                break;
            }
        }

        $store = $this->app->make(ReadModelStore::class);
        DB::connection('pgsql')->flushQueryLog();
        DB::connection('pgsql')->enableQueryLog();
        DB::connection('pgsql_direct')->flushQueryLog();
        DB::connection('pgsql_direct')->enableQueryLog();

        $read = $store->atomicReadFull('quran_metadata', 1, 'global', 'dictionary');

        $sqlCount = count(DB::connection('pgsql')->getQueryLog()) + count(DB::connection('pgsql_direct')->getQueryLog());
        DB::connection('pgsql')->disableQueryLog();
        DB::connection('pgsql_direct')->disableQueryLog();

        $this->assertSame(0, $sqlCount);
        $this->assertSame('HIT', $read->status);
        /** @var array<string, mixed> $body */
        $body = json_decode((string) $read->body, true, 512, JSON_THROW_ON_ERROR);
        $this->assertCount(2, $body['revelation_schemes']);
        $this->assertCount(2, $body['surah_revelations']);
        $this->assertCount(1, $body['layouts']);
        $this->assertCount(1, $body['sajdah_markers']);
    }

    private function createFatihaJson(string $variant): string
    {
        $path = $this->tempDir.'/fatiha-'.$variant.'.json';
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
            ],
        ];
        file_put_contents($path, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        return $path;
    }
}
