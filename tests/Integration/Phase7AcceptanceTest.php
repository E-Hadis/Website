<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Models\User;
use App\Services\Catalog\SourceCatalogService;
use App\Services\Import\Quran\QuranCoreImporter;
use App\Services\Translation\TranslationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class Phase7AcceptanceTest extends IntegrationTestCase
{
    use UsesCommittedDatabase;

    public function test_tafsir_multi_verse_shared_mixed_reader_and_role_aware_catalog(): void
    {
        $conn = DB::connection('pgsql_direct');
        $this->seedFatihaTwoVerses();

        $trId = (int) $conn->table('locales')->insertGetId(['code' => 'tr', 'name' => 'Turkish', 'direction' => 'ltr', 'enabled' => true]);
        $enId = (int) $conn->table('locales')->insertGetId(['code' => 'en', 'name' => 'English', 'direction' => 'ltr', 'enabled' => true]);
        $licId = (int) ($conn->table('licenses')->orderBy('id')->value('id') ?? 0);
        if ($licId === 0) {
            $licId = (int) $conn->table('licenses')->insertGetId(['code' => 'cc-by-4', 'name' => 'CC BY 4.0']);
        }

        $v1 = $conn->table('quran_verses')->where('verse_number', 1)->first(['id']);
        $v2 = $conn->table('quran_verses')->where('verse_number', 2)->first(['id']);
        $v1TextId = (int) $conn->table('quran_verse_texts')->where('verse_id', (int) $v1->id)->value('id');

        // 1. Two translations (TR + EN)
        $tTr = (int) $conn->table('translation_editions')->insertGetId([
            'public_id' => (string) Str::uuid(), 'locale_id' => $trId, 'code' => 'tr-m1', 'kind' => 'import', 'title' => 'TR Meal', 'license_id' => $licId, 'state' => 'published',
        ]);
        $tEn = (int) $conn->table('translation_editions')->insertGetId([
            'public_id' => (string) Str::uuid(), 'locale_id' => $enId, 'code' => 'en-m1', 'kind' => 'import', 'title' => 'EN Meal', 'license_id' => $licId, 'state' => 'published',
        ]);
        /** @var TranslationService $ts */
        $ts = app(TranslationService::class);
        $ts->publishImported(['verse_text_id' => $v1TextId, 'edition_id' => $tTr, 'locale_id' => $trId, 'text' => 'TR Besmele', 'source_text_hash' => hash('sha256', '1:1'), 'license_id' => $licId]);
        $ts->publishImported(['verse_text_id' => $v1TextId, 'edition_id' => $tEn, 'locale_id' => $enId, 'text' => 'EN Bismillah', 'source_text_hash' => hash('sha256', '1:1'), 'license_id' => $licId]);

        // 2. Multi-verse tafsir attached to BOTH v1 and v2 without duplicating body text!
        $wTafsirTr = (int) $conn->table('works')->insertGetId(['public_id' => (string) Str::uuid(), 'original_title' => 'Hak Dini Kur\'an Dili', 'work_type' => 'tafsir', 'publication_state' => 'published']);
        $wTafsirEn = (int) $conn->table('works')->insertGetId(['public_id' => (string) Str::uuid(), 'original_title' => 'Tafsir Ibn Kathir', 'work_type' => 'tafsir', 'publication_state' => 'published']);
        $conn->table('work_titles')->insert([
            ['work_id' => $wTafsirTr, 'locale_id' => $trId, 'title' => 'Elmalılı Tefsiri', 'title_type' => 'primary'],
            ['work_id' => $wTafsirEn, 'locale_id' => $enId, 'title' => 'Tafsir Ibn Kathir (EN)', 'title_type' => 'primary'],
        ]);

        $tafsirEntryTr = (int) $conn->table('tafsir_entries')->insertGetId([
            'work_id' => $wTafsirTr, 'locale_id' => $trId, 'title' => 'Fatiha 1-2 Tefsiri', 'body' => 'Tek satırda 1. ve 2. ayet tefsiri.',
            'content_hash' => hash('sha256', 'tr-tafsir'), 'is_translation' => false, 'license_id' => $licId, 'rights_state' => 'approved',
        ]);
        $conn->table('tafsir_verses')->insert([
            ['tafsir_entry_id' => $tafsirEntryTr, 'verse_id' => (int) $v1->id, 'sort_order' => 1],
            ['tafsir_entry_id' => $tafsirEntryTr, 'verse_id' => (int) $v2->id, 'sort_order' => 2],
        ]);

        $tafsirEntryEn = (int) $conn->table('tafsir_entries')->insertGetId([
            'work_id' => $wTafsirEn, 'locale_id' => $enId, 'title' => 'Fatiha 1 Commentary', 'body' => 'Translated English commentary.',
            'content_hash' => hash('sha256', 'en-tafsir'), 'is_translation' => true, 'license_id' => $licId, 'rights_state' => 'approved',
        ]);
        $conn->table('tafsir_verses')->insert([
            ['tafsir_entry_id' => $tafsirEntryEn, 'verse_id' => (int) $v1->id, 'sort_order' => 1],
        ]);

        // 3. Mixed-language & mixed-type reading selection preserved across UI locale change (TR -> EN)
        $refs = "t-{$tTr},t-{$tEn},w-{$wTafsirTr},w-{$wTafsirEn}";
        $resTrUi = $this->get("/tr/okuyucu/ayet/1/1/{$refs}");
        $resTrUi->assertStatus(200);
        $resTrUi->assertHeader('X-Robots-Tag', 'noindex, follow');
        $items = $resTrUi->json('items');
        $this->assertCount(4, $items);
        $this->assertSame(["t-{$tTr}", "t-{$tEn}", "w-{$wTafsirTr}", "w-{$wTafsirEn}"], array_column($items, 'ref'));
        $this->assertFalse($items[2]['is_translation']); // Native TR tafsir
        $this->assertTrue($items[3]['is_translation']);  // Translated EN tafsir

        // UI locale switched to EN -> warm Redis hit, 0 SQL, same selection preserved!
        $sqlCount = 0;
        DB::listen(static function () use (&$sqlCount): void {
            $sqlCount++;
        });
        $resEnUi = $this->get("/en/reader/verse/1/1/{$refs}");
        $resEnUi->assertStatus(200);
        $this->assertTrue((bool) $resEnUi->json('cache_hit'));
        $this->assertSame(0, $sqlCount);
        $this->assertSame($resTrUi->headers->get('ETag'), $resEnUi->headers->get('ETag'));

        // Multi-verse check on verse 2 returns the SAME tafsirEntryTr without duplication
        $resV2 = $this->get("/tr/okuyucu/ayet/1/2/w-{$wTafsirTr}");
        $resV2->assertStatus(200);
        $this->assertSame($tafsirEntryTr, $resV2->json('items.0.entry_id'));

        // 4. Role-aware SourceCatalogService: author vs translator (0 cross-scope false positives!)
        $authorRoleId = (int) $conn->table('contributor_roles')->insertGetId(['code' => 'author', 'scope_policy' => 'work']);
        $conn->table('contributor_roles')->insertGetId(['code' => 'translator', 'scope_policy' => 'edition']);
        $personId = (int) $conn->table('persons')->insertGetId(['public_id' => (string) Str::uuid(), 'display_name_fallback' => 'Elmalılı Hamdi Yazır']);
        $conn->table('work_authors')->insert(['work_id' => $wTafsirTr, 'person_id' => $personId, 'role_id' => $authorRoleId]);

        /** @var SourceCatalogService $catalog */
        $catalog = app(SourceCatalogService::class);
        $this->assertCount(1, $catalog->listWorksByPersonRole($personId, 'author'));
        $this->assertCount(0, $catalog->listWorksByPersonRole($personId, 'translator'));
        $this->assertSame(2, $catalog->listTranslationEditions()['total']);
        $this->assertSame(1, $catalog->listTranslationEditions('tr')['total']);
    }

    public function test_prayer_times_diyanet_vs_aladhan_zero_sql_warm_and_private_user_isolation(): void
    {
        $conn = DB::connection('pgsql_direct');
        $trId = (int) $conn->table('locales')->insertGetId(['code' => 'tr', 'name' => 'Turkish', 'direction' => 'ltr', 'enabled' => true]);

        // 1. Diyanet vs AlAdhan explicit separation
        $locId = (int) $conn->table('prayer_locations')->insertGetId([
            'country_code' => 'tr', 'city_slug' => 'istanbul', 'district_slug' => '', 'name' => 'İstanbul',
            'latitude' => 41.0082, 'longitude' => 28.9784, 'timezone' => 'Europe/Istanbul', 'diyanet_region_id' => '9541',
        ]);
        $mDiyanet = (int) $conn->table('prayer_methods')->insertGetId([
            'code' => 'diyanet', 'provider' => 'diyanet', 'name' => 'Diyanet İşleri Başkanlığı', 'is_official' => true,
        ]);
        $mAladhan = (int) $conn->table('prayer_methods')->insertGetId([
            'code' => 'aladhan-mwl', 'provider' => 'aladhan', 'name' => 'Muslim World League (AlAdhan)', 'is_official' => false,
        ]);

        $conn->table('prayer_calendars')->insert([
            [
                'location_id' => $locId, 'method_id' => $mDiyanet, 'gregorian_date' => '2026-03-01', 'hijri_date' => '1447-09-11',
                'fajr' => '05:55', 'sunrise' => '07:19', 'dhuhr' => '13:22', 'asr' => '16:31', 'maghrib' => '19:12', 'isha' => '20:31',
            ],
            [
                'location_id' => $locId, 'method_id' => $mAladhan, 'gregorian_date' => '2026-03-01', 'hijri_date' => '1447-09-11',
                'fajr' => '05:49', 'sunrise' => '07:19', 'dhuhr' => '13:22', 'asr' => '16:31', 'maghrib' => '19:10', 'isha' => '20:36',
            ],
        ]);
        $conn->table('religious_calendar_days')->insert([
            'gregorian_date' => '2026-03-16', 'hijri_date' => '1447-09-26', 'code' => 'kadir_gecesi', 'locale_id' => $trId, 'title' => 'Kadir Gecesi',
        ]);

        $diyanetRes = $this->get('/tr/namaz-vakitleri/tr/istanbul/diyanet/2026-03');
        $diyanetRes->assertStatus(200);
        $this->assertSame('diyanet', $diyanetRes->json('method.provider'));
        $this->assertTrue((bool) $diyanetRes->json('method.is_official'));
        $this->assertSame('05:55', $diyanetRes->json('days.0.fajr'));
        $this->assertCount(1, $diyanetRes->json('religious_days'));

        $aladhanRes = $this->get('/tr/namaz-vakitleri/tr/istanbul/aladhan-mwl/2026-03');
        $aladhanRes->assertStatus(200);
        $this->assertSame('aladhan', $aladhanRes->json('method.provider'));
        $this->assertFalse((bool) $aladhanRes->json('method.is_official'));
        $this->assertSame('05:49', $aladhanRes->json('days.0.fajr'));

        // Warm Redis hit -> 0 SQL + 304
        $sqlCount = 0;
        DB::listen(static function () use (&$sqlCount): void {
            $sqlCount++;
        });
        $warmPrayer = $this->get('/tr/namaz-vakitleri/tr/istanbul/diyanet/2026-03');
        $warmPrayer->assertStatus(200);
        $this->assertTrue((bool) $warmPrayer->json('cache_hit'));
        $this->assertSame(0, $sqlCount);
        $this->withHeader('If-None-Match', (string) $warmPrayer->headers->get('ETag'))
            ->get('/tr/namaz-vakitleri/tr/istanbul/diyanet/2026-03')
            ->assertStatus(304);

        // 2. Private bookmarks & reading preferences isolation (private, no-store; cross-user 404)
        $userA = User::factory()->create();
        $userB = User::factory()->create();

        $this->get('/tr/hesap/yer-imleri')->assertStatus(401);

        $created = $this->actingAs($userA)->postJson('/tr/hesap/yer-imleri', [
            'entity_type' => 'quran_surah',
            'entity_id' => 1,
            'folder' => 'favoriler',
            'note' => 'Fatiha notum',
        ]);
        $created->assertStatus(201);
        $this->assertStringContainsString('no-store', (string) $created->headers->get('Cache-Control'));
        $bmId = (int) $created->json('id');

        // User B cannot see or delete User A's bookmark!
        $bList = $this->actingAs($userB)->get('/tr/hesap/yer-imleri');
        $bList->assertStatus(200);
        $this->assertSame([], $bList->json('items'));
        $this->actingAs($userB)->delete("/tr/hesap/yer-imleri/{$bmId}")->assertStatus(404);

        // User A can delete their own bookmark
        $this->actingAs($userA)->delete("/tr/hesap/yer-imleri/{$bmId}")->assertStatus(200);

        // Private reading preferences round-trip
        $prefRes = $this->actingAs($userA)->putJson('/tr/hesap/okuma-tercihleri', [
            'locale_ids' => [$trId],
            'refs' => 't-1,w-2',
            'default_view_mode' => 'side_by_side',
        ]);
        $prefRes->assertStatus(200);
        $this->assertStringContainsString('no-store', (string) $prefRes->headers->get('Cache-Control'));
        $this->assertSame(['t-1', 'w-2'], $prefRes->json('refs'));
    }

    private function seedFatihaTwoVerses(): void
    {
        $path = sys_get_temp_dir().'/phase7-fatiha-'.bin2hex(random_bytes(4)).'.json';
        file_put_contents($path, json_encode([
            'surahs' => [
                [
                    'number' => 1,
                    'canonical_verse_count' => 2,
                    'revelation_type' => 'meccan',
                    'name_ar' => 'الفاتحة',
                    'verses' => [
                        ['number' => 1, 'exact_text' => 'بِسْمِ اللَّهِ الرَّحْمَٰنِ الرَّحِيمِ'],
                        ['number' => 2, 'exact_text' => 'الْحَمْدُ لِلَّهِ رَبِّ الْعَالَمِينَ'],
                    ],
                ],
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        try {
            $this->app->make(QuranCoreImporter::class)->importFromJsonFile($path);
        } finally {
            @unlink($path);
        }
    }
}
