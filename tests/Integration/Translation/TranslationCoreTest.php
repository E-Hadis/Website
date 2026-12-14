<?php

declare(strict_types=1);

namespace Tests\Integration\Translation;

use App\Services\Import\Quran\QuranCoreImporter;
use App\Services\ReadModel\ProjectionWorker;
use App\Services\ReadModel\ReadModelStore;
use App\Services\Translation\TranslationService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Tests\Integration\IntegrationTestCase;
use Tests\Integration\UsesCommittedDatabase;

class TranslationCoreTest extends IntegrationTestCase
{
    use UsesCommittedDatabase;

    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();
        Redis::connection('cache')->flushdb();
        Redis::connection('state')->flushdb();

        $this->tempDir = sys_get_temp_dir().'/ehadis-trans-core-'.bin2hex(random_bytes(4));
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

    public function test_100_locales_10_tr_editions_immutable_revisions_composite_fks_and_etag_isolation(): void
    {
        $quranPath = $this->createFatihaJson();
        $this->app->make(QuranCoreImporter::class)->importFromJsonFile($quranPath);

        $conn = DB::connection('pgsql_direct');
        $surahId = (int) $conn->table('quran_surahs')->where('number', 1)->value('id');
        $v1Text = $conn->table('quran_verse_texts')->orderBy('id')->first(['id', 'checksum']);
        $this->assertNotNull($v1Text);
        $v1TextId = (int) $v1Text->id;
        $v1Hash = (string) $v1Text->checksum;

        $licenseId = (int) $conn->table('licenses')->orderBy('id')->value('id');
        if ($licenseId === 0) {
            $licenseId = (int) $conn->table('licenses')->insertGetId([
                'code' => 'cc-by-4.0',
                'name' => 'CC BY 4.0',
            ]);
        }

        $trLocaleId = (int) $conn->table('locales')->insertGetId([
            'code' => 'tr',
            'name' => 'Turkish',
            'direction' => 'ltr',
            'enabled' => true,
        ]);

        $service = $this->app->make(TranslationService::class);

        // 1. 10 Turkish editions on the SAME verse_text_id (§12 / TASK-0310).
        $trEditionIds = [];
        for ($i = 1; $i <= 10; $i++) {
            $edId = (int) $conn->table('translation_editions')->insertGetId([
                'public_id' => (string) Str::uuid(),
                'locale_id' => $trLocaleId,
                'code' => 'tr-meal-'.$i,
                'kind' => 'import',
                'title' => 'Türkçe Meal #'.$i,
                'license_id' => $licenseId,
                'state' => 'published',
            ]);
            $trEditionIds[] = $edId;

            $service->publishImported([
                'verse_text_id' => $v1TextId,
                'edition_id' => $edId,
                'locale_id' => $trLocaleId,
                'text' => 'Rahman ve Rahim olan Allah\'ın adıyla (Meal #'.$i.')',
                'source_text_hash' => $v1Hash,
                'license_id' => $licenseId,
            ]);
        }

        // 2. 100 distinct locales (1 edition each) on the SAME verse_text_id -> 110 targets, quran_verses STILL 1!
        $otherEditionId = 0;
        for ($i = 1; $i <= 100; $i++) {
            $lid = (int) $conn->table('locales')->insertGetId([
                'code' => 'x'.str_pad((string) $i, 2, '0', STR_PAD_LEFT).'-tr',
                'name' => 'Lang '.$i,
                'direction' => 'ltr',
                'enabled' => true,
            ]);
            $edId = (int) $conn->table('translation_editions')->insertGetId([
                'public_id' => (string) Str::uuid(),
                'locale_id' => $lid,
                'code' => 'lang-'.$i.'-ed',
                'kind' => 'import',
                'title' => 'Lang '.$i.' Edition',
                'license_id' => $licenseId,
                'state' => 'published',
            ]);
            if ($i === 1) {
                $otherEditionId = $edId;
            }
            $service->publishImported([
                'verse_text_id' => $v1TextId,
                'edition_id' => $edId,
                'locale_id' => $lid,
                'text' => 'Translation in lang '.$i,
                'source_text_hash' => $v1Hash,
                'license_id' => $licenseId,
            ]);
        }

        $this->assertSame(110, $conn->table('translation_targets')->count());
        $this->assertSame(110, $conn->table('quran_translations')->count());
        $this->assertSame(1, $conn->table('quran_verses')->count());

        // 3. Re-importing identical content_hash emits 0 new revision & 0 publication version bump.
        $sameRes = $service->publishImported([
            'verse_text_id' => $v1TextId,
            'edition_id' => $trEditionIds[0],
            'locale_id' => $trLocaleId,
            'text' => 'Rahman ve Rahim olan Allah\'ın adıyla (Meal #1)',
            'source_text_hash' => $v1Hash,
            'license_id' => $licenseId,
        ]);
        $this->assertFalse($sameRes['changed']);
        $this->assertSame(1, $sameRes['publication_version']);

        // 4. Negative constraints:
        // (a) Mismatched edition.locale_id vs target.locale_id rejected by composite FK.
        $arLocaleId = (int) $conn->table('locales')->where('code', 'ar')->value('id');
        $localeMismatchRejected = false;
        try {
            $conn->table('translation_targets')->insert([
                'verse_text_id' => $v1TextId,
                'locale_id' => $arLocaleId,
                'edition_id' => $trEditionIds[0], // belongs to tr, NOT ar!
            ]);
        } catch (QueryException) {
            $localeMismatchRejected = true;
        }
        $this->assertTrue($localeMismatchRejected);

        // (b) Updating an immutable translation_revision rejected by PostgreSQL trigger.
        $revUpdateRejected = false;
        try {
            $conn->table('translation_revisions')->where('id', $sameRes['revision_id'])->update(['text' => 'mutated']);
        } catch (QueryException) {
            $revUpdateRejected = true;
        }
        $this->assertTrue($revUpdateRejected);

        // (c) Linking a revision from target B into target A's publication rejected by composite FK.
        $otherTargetId = (int) $conn->table('translation_targets')->where('edition_id', $otherEditionId)->value('id');
        $otherRevId = (int) $conn->table('translation_revisions')->where('target_id', $otherTargetId)->value('id');
        $crossRevRejected = false;
        try {
            $conn->table('translation_publications')
                ->where('target_id', $sameRes['target_id'])
                ->update(['current_revision_id' => $otherRevId]);
        } catch (QueryException) {
            $crossRevRejected = true;
        }
        $this->assertTrue($crossRevRejected);

        // 5. No-reader auto-warm + ETag isolation: updating tr edition #1 changes ONLY tr edition #1 ETag;
        // Arabic surah ETag and other language edition ETag MUST remain unchanged (§6.2, §12).
        $worker = $this->app->make(ProjectionWorker::class);
        for ($i = 0; $i < 40; $i++) {
            if ($worker->runOnce(200) === 0) {
                break;
            }
        }

        $store = $this->app->make(ReadModelStore::class);
        $arBefore = $store->atomicReadFull('quran_surah', $surahId, 'global', 'detail');
        $otherBefore = $store->atomicReadFull('quran_meal', $surahId, 'ed'.$otherEditionId, 'surah_edition');
        $tr1Before = $store->atomicReadFull('quran_meal', $surahId, 'ed'.$trEditionIds[0], 'surah_edition');

        $this->assertSame('HIT', $arBefore->status);
        $this->assertSame('HIT', $otherBefore->status);
        $this->assertSame('HIT', $tr1Before->status);

        // Publish v2 for tr edition #1 only.
        $v2Res = $service->publishImported([
            'verse_text_id' => $v1TextId,
            'edition_id' => $trEditionIds[0],
            'locale_id' => $trLocaleId,
            'text' => 'Rahmân ve Rahîm olan Allah\'ın adıyla (Güncel Revizyon 2)',
            'source_text_hash' => $v1Hash,
            'license_id' => $licenseId,
        ]);
        $this->assertTrue($v2Res['changed']);
        $this->assertSame(2, $v2Res['publication_version']);

        for ($i = 0; $i < 10; $i++) {
            if ($worker->runOnce(100) === 0) {
                break;
            }
        }

        $arAfter = $store->atomicReadFull('quran_surah', $surahId, 'global', 'detail');
        $otherAfter = $store->atomicReadFull('quran_meal', $surahId, 'ed'.$otherEditionId, 'surah_edition');
        $tr1After = $store->atomicReadFull('quran_meal', $surahId, 'ed'.$trEditionIds[0], 'surah_edition');

        $this->assertNotSame($tr1Before->etag, $tr1After->etag);
        $this->assertSame($arBefore->etag, $arAfter->etag);
        $this->assertSame($otherBefore->etag, $otherAfter->etag);
    }

    private function createFatihaJson(): string
    {
        $path = $this->tempDir.'/fatiha.json';
        file_put_contents($path, json_encode([
            'surahs' => [
                [
                    'number' => 1,
                    'canonical_verse_count' => 1,
                    'revelation_type' => 'meccan',
                    'name_ar' => 'الفاتحة',
                    'verses' => [
                        ['number' => 1, 'exact_text' => 'بِسْمِ اللَّهِ الرَّحْمَٰنِ الرَّحِيمِ'],
                    ],
                ],
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        return $path;
    }
}
