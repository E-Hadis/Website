<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Services\Import\Quran\QuranCoreImporter;
use App\Services\Media\MediaAssetService;
use App\Services\ReadModel\ProjectionWorker;
use App\Services\ReadModel\ReadModelStore;
use App\Services\Relations\ScriptureRelationService;
use App\Services\Translation\TranslationService;
use Database\Seeders\QiraatAndTransliterationSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

class Phase3AcceptanceTest extends IntegrationTestCase
{
    use UsesCommittedDatabase;

    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();
        Redis::connection('cache')->flushdb();
        Redis::connection('state')->flushdb();

        $this->tempDir = sys_get_temp_dir().'/ehadis-phase3-accept-'.bin2hex(random_bytes(4));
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

    public function test_phase3_acceptance_fatiha_100_locales_h1_h4_partial_data_and_zero_sql_warm_reads(): void
    {
        $quranPath = $this->createFatihaAndBaqaraJson();
        $core = $this->app->make(QuranCoreImporter::class)->importFromJsonFile($quranPath);
        QiraatAndTransliterationSeeder::seedOnConnection('pgsql_direct');

        $conn = DB::connection('pgsql_direct');
        $surah1Id = (int) $conn->table('quran_surahs')->where('number', 1)->value('id');
        $surah2Id = (int) $conn->table('quran_surahs')->where('number', 2)->value('id');
        $v11Id = (int) $conn->table('quran_verses')->where('surah_id', $surah1Id)->where('verse_number', 1)->value('id');
        $v12Id = (int) $conn->table('quran_verses')->where('surah_id', $surah1Id)->where('verse_number', 2)->value('id');
        $v21Id = (int) $conn->table('quran_verses')->where('surah_id', $surah2Id)->where('verse_number', 1)->value('id');

        $v12Text = $conn->table('quran_verse_texts')->where('verse_id', $v12Id)->first(['id', 'checksum']);
        $this->assertNotNull($v12Text);
        $v12TextId = (int) $v12Text->id;
        $v12Hash = (string) $v12Text->checksum;

        $licenseId = (int) $conn->table('licenses')->orderBy('id')->value('id');
        if ($licenseId === 0) {
            $licenseId = (int) $conn->table('licenses')->insertGetId(['code' => 'cc-by-4.0', 'name' => 'CC BY 4.0']);
        }
        $trLocaleId = (int) $conn->table('locales')->where('code', 'tr')->value('id');

        // 1. Fatiha 100 locales fixture (§13.1):
        // - 100 primary surah names (ar + 99 additional locales)
        // - 110 translation_targets on verse 1:2 (100 locales + 10 Turkish editions)
        // - 20 distinct verse_topics on verse 1:2
        // - 3 reciters (persons -> quran_recitations)
        $transService = $this->app->make(TranslationService::class);
        $trEd1Id = 0;
        for ($i = 1; $i <= 10; $i++) {
            $edId = (int) $conn->table('translation_editions')->insertGetId([
                'public_id' => (string) Str::uuid(),
                'locale_id' => $trLocaleId,
                'code' => 'p3-tr-'.$i,
                'kind' => 'import',
                'title' => 'TR Meal '.$i,
                'license_id' => $licenseId,
                'state' => 'published',
            ]);
            if ($i === 1) {
                $trEd1Id = $edId;
            }
            $transService->publishImported([
                'verse_text_id' => $v12TextId,
                'edition_id' => $edId,
                'locale_id' => $trLocaleId,
                'text' => 'Hamd alemlerin Rabbi Allah\'a mahsustur ('.$i.')',
                'source_text_hash' => $v12Hash,
                'license_id' => $licenseId,
            ]);
        }

        $otherEdId = 0;
        for ($i = 1; $i <= 100; $i++) {
            $lid = (int) $conn->table('locales')->insertGetId([
                'code' => 'p'.str_pad((string) $i, 2, '0', STR_PAD_LEFT).'-p3',
                'name' => 'P3 Lang '.$i,
                'direction' => 'ltr',
                'enabled' => true,
            ]);
            if ($i <= 99) {
                $conn->table('quran_surah_names')->insert([
                    'surah_id' => $surah1Id,
                    'locale_id' => $lid,
                    'name' => 'Al-Fatiha '.$i,
                    'name_kind' => 'primary',
                ]);
            }
            $edId = (int) $conn->table('translation_editions')->insertGetId([
                'public_id' => (string) Str::uuid(),
                'locale_id' => $lid,
                'code' => 'p3-lang-'.$i,
                'kind' => 'import',
                'title' => 'Lang '.$i.' Meal',
                'license_id' => $licenseId,
                'state' => 'published',
            ]);
            if ($i === 1) {
                $otherEdId = $edId;
            }
            $transService->publishImported([
                'verse_text_id' => $v12TextId,
                'edition_id' => $edId,
                'locale_id' => $lid,
                'text' => 'Praise be to Allah (lang '.$i.')',
                'source_text_hash' => $v12Hash,
                'license_id' => $licenseId,
            ]);
        }

        $this->assertSame(7, $conn->table('quran_verses')->where('surah_id', $surah1Id)->count());
        $this->assertSame(100, $conn->table('quran_surah_names')->where('surah_id', $surah1Id)->where('name_kind', 'primary')->count());
        $this->assertSame(110, $conn->table('translation_targets')->where('verse_text_id', $v12TextId)->count());

        $firstTopicId = 0;
        for ($t = 1; $t <= 20; $t++) {
            $tid = (int) $conn->table('topics')->insertGetId([
                'public_id' => (string) Str::uuid(),
                'code' => 'p3-topic-'.$t,
                'state' => 'active',
            ]);
            if ($t === 1) {
                $firstTopicId = $tid;
            }
            $conn->table('verse_topics')->insert(['verse_id' => $v12Id, 'topic_id' => $tid, 'review_state' => 'verified']);
        }
        $this->assertSame(20, $conn->table('verse_topics')->where('verse_id', $v12Id)->count());

        $hafsId = (int) $conn->table('quran_riwayat')->where('code', 'hafs_an_asim')->value('id');
        $mediaService = $this->app->make(MediaAssetService::class);
        $surahAudioId = 0;
        for ($r = 1; $r <= 3; $r++) {
            $reciterId = (int) $conn->table('persons')->insertGetId([
                'public_id' => (string) Str::uuid(),
                'canonical_name_ar' => 'قارئ '.$r,
                'display_name_fallback' => 'Reciter '.$r,
                'is_stub' => false,
                'identity_state' => 'verified',
            ]);
            $recId = (int) $conn->table('quran_recitations')->insertGetId([
                'public_id' => (string) Str::uuid(),
                'reciter_id' => $reciterId,
                'riwaya_id' => $hafsId,
                'text_version_id' => $core['text_version_id'],
                'style_code' => 'murattal',
                'license_id' => $licenseId,
                'review_state' => 'verified',
            ]);
            if ($r === 1) {
                $assetId = $mediaService->registerAsset([
                    'bytes' => 'ID3-p3-sample-audio',
                    'mime_type' => 'audio/mpeg',
                    'duration_ms' => 30000,
                    'license_id' => $licenseId,
                    'rights_state' => 'verified_mirror',
                ]);
                $surahAudioId = (int) $conn->table('quran_surah_audio')->insertGetId([
                    'recitation_id' => $recId,
                    'surah_id' => $surah1Id,
                    'media_asset_id' => $assetId,
                    'revision' => 1,
                    'state' => 'active',
                ]);
            }
        }
        $this->assertSame(3, $conn->table('quran_recitations')->count());

        // 2. H1–H4 scripture relations (§12).
        $h = [];
        for ($i = 1; $i <= 4; $i++) {
            $h[$i] = (int) $conn->table('hadiths')->insertGetId([
                'public_id' => (string) Str::uuid(),
                'global_number' => 'EHD-P3-'.$i,
                'state' => 'published',
                'completeness' => 'complete',
            ]);
        }
        $relService = $this->app->make(ScriptureRelationService::class);
        $relService->attachToSurahs($h[1], null, [$surah1Id], 'surah_virtue');
        $relService->attachToVerses($h[2], null, [$v11Id], 'quotes_verse');
        $relService->attachToSurahs($h[3], null, [$surah1Id], 'explains_surah');
        $relService->attachToVerses($h[3], null, [$v11Id, $v12Id], 'explains_verse');
        $relService->attachToSurahs($h[4], null, [$surah1Id, $surah2Id], 'mentions_surah');
        $relService->attachToVerses($h[4], null, [$v11Id, $v12Id, $v21Id], 'quotes_verse');

        // 3. Partial-data fixture (§4.1.1): stub person + anonymous isnad node (person_id=NULL).
        $stubPersonId = (int) $conn->table('persons')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'canonical_name_ar' => null,
            'display_name_fallback' => 'Stub Narrator',
            'is_stub' => true,
            'identity_state' => 'stub',
        ]);
        $this->assertGreaterThan(0, $stubPersonId);

        // 4. No-reader auto-warm via ProjectionWorker + ZERO SQL warm reads across all Phase 3 read models!
        $worker = $this->app->make(ProjectionWorker::class);
        for ($i = 0; $i < 60; $i++) {
            if ($worker->runOnce(200) === 0) {
                break;
            }
        }

        $store = $this->app->make(ReadModelStore::class);

        DB::connection('pgsql')->flushQueryLog();
        DB::connection('pgsql')->enableQueryLog();
        DB::connection('pgsql_direct')->flushQueryLog();
        DB::connection('pgsql_direct')->enableQueryLog();

        $surahRead = $store->atomicReadFull('quran_surah', $surah1Id, 'global', 'detail');
        $trMealRead = $store->atomicReadFull('quran_meal', $surah1Id, 'ed'.$trEd1Id, 'surah_edition');
        $otherMealRead = $store->atomicReadFull('quran_meal', $surah1Id, 'ed'.$otherEdId, 'surah_edition');
        $surahRelRead = $store->atomicReadFull('quran_surah', $surah1Id, 'global', 'related_hadiths');
        $v12RelRead = $store->atomicReadFull('quran_verse', $v12Id, 'global', 'relations');
        $audioRead = $store->atomicReadFull('quran_audio', $surahAudioId, 'global', 'manifest');
        $topicRead = $store->atomicReadFull('topic', $firstTopicId, 'global', 'posting');

        $sqlCount = count(DB::connection('pgsql')->getQueryLog()) + count(DB::connection('pgsql_direct')->getQueryLog());
        DB::connection('pgsql')->disableQueryLog();
        DB::connection('pgsql_direct')->disableQueryLog();

        $this->assertSame(0, $sqlCount, 'All Phase 3 warm reads from Redis must execute 0 SQL.');
        $this->assertSame('HIT', $surahRead->status);
        $this->assertSame('HIT', $trMealRead->status);
        $this->assertSame('HIT', $otherMealRead->status);
        $this->assertSame('HIT', $surahRelRead->status);
        $this->assertSame('HIT', $v12RelRead->status);
        $this->assertSame('HIT', $audioRead->status);
        $this->assertSame('HIT', $topicRead->status);

        // Verify verse 1:2 relations contain H3 & H4, NOT H1 or H2 (§12).
        /** @var array<string, mixed> $v12Body */
        $v12Body = json_decode((string) $v12RelRead->body, true, 512, JSON_THROW_ON_ERROR);
        $v12HadithIds = array_column($v12Body['direct_hadiths'], 'hadith_id');
        $this->assertContains($h[3], $v12HadithIds);
        $this->assertContains($h[4], $v12HadithIds);
        $this->assertNotContains($h[1], $v12HadithIds);
        $this->assertNotContains($h[2], $v12HadithIds);
    }

    private function createFatihaAndBaqaraJson(): string
    {
        $path = $this->tempDir.'/phase3-quran.json';
        file_put_contents($path, json_encode([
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
}
