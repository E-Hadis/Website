<?php

declare(strict_types=1);

namespace Tests\Integration\ReadModel;

use App\Services\Import\Quran\QuranCoreImporter;
use App\Services\ReadModel\ProjectionWorker;
use App\Services\ReadModel\ReadModelStore;
use App\Services\Relations\ScriptureRelationService;
use App\Services\Translation\TranslationService;
use Database\Seeders\QiraatAndTransliterationSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Tests\Integration\IntegrationTestCase;
use Tests\Integration\UsesCommittedDatabase;

class Phase4BuildersAndInvalidationTest extends IntegrationTestCase
{
    use UsesCommittedDatabase;

    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();
        Redis::connection('cache')->flushdb();
        Redis::connection('state')->flushdb();

        $this->tempDir = sys_get_temp_dir().'/ehadis-p4-inv-'.bin2hex(random_bytes(4));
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

    public function test_narration_and_transliteration_builders_draft_isolation_and_targeted_invalidation(): void
    {
        $quranPath = $this->createQuranFixture();
        $this->app->make(QuranCoreImporter::class)->importFromJsonFile($quranPath);
        QiraatAndTransliterationSeeder::seedOnConnection('pgsql_direct');

        $conn = DB::connection('pgsql_direct');
        $surahId = (int) $conn->table('quran_surahs')->where('number', 1)->value('id');
        $v1Id = (int) $conn->table('quran_verses')->where('surah_id', $surahId)->where('verse_number', 1)->value('id');
        $v2Id = (int) $conn->table('quran_verses')->where('surah_id', $surahId)->where('verse_number', 2)->value('id');
        $v1Text = $conn->table('quran_verse_texts')->where('verse_id', $v1Id)->first(['id', 'checksum']);
        $this->assertNotNull($v1Text);

        $trLocaleId = (int) $conn->table('locales')->where('code', 'tr')->value('id');
        $licenseId = (int) $conn->table('licenses')->orderBy('id')->value('id');
        if ($licenseId === 0) {
            $licenseId = (int) $conn->table('licenses')->insertGetId(['code' => 'cc-by-4.0', 'name' => 'CC BY 4.0']);
        }

        // Create Turkish meal + Turkish transliteration.
        $editionId = (int) $conn->table('translation_editions')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'locale_id' => $trLocaleId,
            'code' => 'p4-tr-ed',
            'kind' => 'import',
            'title' => 'P4 Turkish Meal',
            'license_id' => $licenseId,
            'state' => 'published',
        ]);
        $this->app->make(TranslationService::class)->publishImported([
            'verse_text_id' => (int) $v1Text->id,
            'edition_id' => $editionId,
            'locale_id' => $trLocaleId,
            'text' => 'Rahman ve Rahim olan Allah\'ın adıyla',
            'source_text_hash' => (string) $v1Text->checksum,
            'license_id' => $licenseId,
        ]);

        $schemeId = (int) $conn->table('transliteration_schemes')->where('code', 'tr_latn_diyanet_v1')->value('id');
        $translitId = (int) $conn->table('quran_transliterations')->insertGetId([
            'verse_text_id' => (int) $v1Text->id,
            'scheme_id' => $schemeId,
            'text' => 'Bismillahirrahmanirrahim',
            'revision' => 1,
            'review_state' => 'verified',
        ]);

        // Create published narration with 1 verified note and 1 draft note (draft MUST NOT leak!).
        $sourceVersionId = (int) $conn->table('source_versions')->orderBy('id')->value('id');
        $rawRecordId = (int) $conn->table('raw_records')->insertGetId([
            'source_version_id' => $sourceVersionId,
            'source_table' => 'hadiths',
            'source_key' => 'p4-nar-1',
            'raw_json' => json_encode(['id' => 1], JSON_THROW_ON_ERROR),
            'content_hash' => hash('sha256', 'p4-nar-1'),
        ]);
        $citationId = (int) $conn->table('source_citations')->insertGetId([
            'locator' => 'Sahih al-Bukhari #1',
        ]);
        $narrationId = (int) $conn->table('hadith_narrations')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'source_entry_key' => 'p4-nar-1',
            'citation_id' => $citationId,
            'raw_record_id' => $rawRecordId,
            'state' => 'published',
        ]);
        $conn->table('scholarly_notes')->insert([
            [
                'public_id' => (string) Str::uuid(),
                'narration_id' => $narrationId,
                'kind' => 'lexical',
                'original_text' => 'Verified lexical note',
                'review_state' => 'verified',
            ],
            [
                'public_id' => (string) Str::uuid(),
                'narration_id' => $narrationId,
                'kind' => 'lexical',
                'original_text' => 'Secret draft note',
                'review_state' => 'draft',
            ],
        ]);

        // Create hadith linked to verse 1:1.
        $hadithId = (int) $conn->table('hadiths')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'global_number' => 'EHD-P4-1',
            'state' => 'published',
            'completeness' => 'complete',
        ]);
        $relIds = $this->app->make(ScriptureRelationService::class)->attachToVerses($hadithId, null, [$v1Id], 'quotes_verse');

        $worker = $this->app->make(ProjectionWorker::class);
        for ($i = 0; $i < 30; $i++) {
            if ($worker->runOnce(100) === 0) {
                break;
            }
        }

        $store = $this->app->make(ReadModelStore::class);

        // 1. Verify NarrationDetailBuilder omits draft note and executes 0 SQL on warm read.
        DB::connection('pgsql')->flushQueryLog();
        DB::connection('pgsql')->enableQueryLog();
        $narRead = $store->atomicReadFull('narration', $narrationId, 'global', 'detail');
        $arBefore = $store->atomicReadFull('quran_surah', $surahId, 'global', 'detail');
        $trBefore = $store->atomicReadFull('quran_meal', $surahId, 'ed'.$editionId, 'surah_edition');
        $translitBefore = $store->atomicReadFull('quran_transliteration', $surahId, 'sch'.$schemeId, 'surah_scheme');
        $sqlCount = count(DB::connection('pgsql')->getQueryLog());
        DB::connection('pgsql')->disableQueryLog();

        $this->assertSame(0, $sqlCount);
        $this->assertSame('HIT', $narRead->status);
        $this->assertSame('HIT', $translitBefore->status);

        /** @var array<string, mixed> $narBody */
        $narBody = json_decode((string) $narRead->body, true, 512, JSON_THROW_ON_ERROR);
        $this->assertCount(1, $narBody['scholarly_notes']);
        $this->assertSame('Verified lexical note', $narBody['scholarly_notes'][0]['original_text']);

        // 2. Targeted invalidation: updating transliteration updates ONLY transliteration ETag; Arabic & Turkish meal ETags stay identical!
        $conn->table('quran_transliterations')->where('id', $translitId)->update(['text' => 'Bismillâhirrahmânirrahîm']);
        for ($i = 0; $i < 15; $i++) {
            if ($worker->runOnce(100) === 0) {
                break;
            }
        }

        $arAfter = $store->atomicReadFull('quran_surah', $surahId, 'global', 'detail');
        $trAfter = $store->atomicReadFull('quran_meal', $surahId, 'ed'.$editionId, 'surah_edition');
        $translitAfter = $store->atomicReadFull('quran_transliteration', $surahId, 'sch'.$schemeId, 'surah_scheme');

        $this->assertNotSame($translitBefore->etag, $translitAfter->etag);
        $this->assertSame($arBefore->etag, $arAfter->etag);
        $this->assertSame($trBefore->etag, $trAfter->etag);

        // 3. Moving hadith_verse_relation from verse 1:1 -> verse 1:2 invalidates BOTH old verse 1:1 and new verse 1:2!
        $conn->table('hadith_verse_relations')->where('id', $relIds[0])->update(['verse_id' => $v2Id]);
        for ($i = 0; $i < 15; $i++) {
            if ($worker->runOnce(100) === 0) {
                break;
            }
        }

        $v1RelAfter = $store->atomicReadFull('quran_verse', $v1Id, 'global', 'relations');
        $v2RelAfter = $store->atomicReadFull('quran_verse', $v2Id, 'global', 'relations');
        $this->assertSame('HIT', $v1RelAfter->status);
        $this->assertSame('HIT', $v2RelAfter->status);
        /** @var array<string, mixed> $v1Body */
        $v1Body = json_decode((string) $v1RelAfter->body, true, 512, JSON_THROW_ON_ERROR);
        /** @var array<string, mixed> $v2Body */
        $v2Body = json_decode((string) $v2RelAfter->body, true, 512, JSON_THROW_ON_ERROR);
        $this->assertCount(0, $v1Body['direct_hadiths']);
        $this->assertCount(1, $v2Body['direct_hadiths']);
    }

    private function createQuranFixture(): string
    {
        $path = $this->tempDir.'/p4-quran.json';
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
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        return $path;
    }
}
