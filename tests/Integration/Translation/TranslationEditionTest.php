<?php

declare(strict_types=1);

namespace Tests\Integration\Translation;

use App\Models\ContributorRole;
use App\Models\License;
use App\Models\Locale;
use App\Models\Person;
use App\Models\TranslationEdition;
use App\Models\TranslationEditionContributor;
use App\Models\Work;
use App\Models\WorkEdition;
use App\Services\ContributorService;
use App\Services\ReadModel\CacheKey;
use App\Services\ReadModel\ProjectionMetrics;
use App\Services\ReadModel\ReadModelStore;
use App\Services\ReadModel\RedisCircuitBreaker;
use Database\Seeders\ContributorRoleSeeder;
use Database\Seeders\LicenseSeeder;
use Database\Seeders\LocaleSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Tests\Integration\IntegrationTestCase;
use Tests\Integration\UsesCommittedDatabase;
use Tests\Support\QueryCounter;

final class TranslationEditionTest extends IntegrationTestCase
{
    use UsesCommittedDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resetCommittedDatabase();

        app(RedisCircuitBreaker::class)->reset();
        app(ProjectionMetrics::class)->reset();
        Redis::connection('cache')->command('flushdb');

        $stateKeys = [];
        for ($localeId = 1; $localeId <= 10; $localeId++) {
            foreach (['tr', 'en', 'ar', 'de'] as $code) {
                $stateKeys[] = CacheKey::head('edition_catalog', $localeId, $code, 'locale');
            }
        }
        Redis::connection('state')->command('del', [$stateKeys]);
    }

    public function test_linked_and_independent_translation_editions_resolve_credits_and_auto_warm_catalog(): void
    {
        (new LocaleSeeder)->run();
        (new LicenseSeeder)->run();
        (new ContributorRoleSeeder)->run();

        $tr = Locale::query()->where('code', 'tr')->firstOrFail();
        $ccBy = License::query()->where('code', 'CC-BY-4.0')->firstOrFail();

        $author = Person::query()->create([
            'public_id' => (string) Str::uuid(),
            'display_name_fallback' => 'Klasik Müellif',
            'identity_state' => 'verified',
        ]);
        $translator = Person::query()->create([
            'public_id' => (string) Str::uuid(),
            'display_name_fallback' => 'Ahmet Davudoğlu',
            'identity_state' => 'verified',
        ]);

        $work = Work::query()->create([
            'public_id' => (string) Str::uuid(),
            'original_title' => 'Sahih-i Müslim',
            'publication_state' => 'published',
        ]);
        $workEdition = WorkEdition::query()->create([
            'public_id' => (string) Str::uuid(),
            'work_id' => $work->id,
            'locale_id' => $tr->id,
            'edition_label' => 'Sönmez Neşriyat 1977',
            'state' => 'published',
        ]);

        /** @var ContributorService $contributors */
        $contributors = app(ContributorService::class);
        $contributors->assignWorkAuthor($work, $author, 'author', 1, 'İmam Müslim', null, 'verified');
        $contributors->assignEditionContributor($workEdition, $translator, 'translator', 1, 'A. Davudoğlu', null, 'verified');

        // 1) Bibliographically linked edition (work_edition_id NOT NULL)
        $linkedEdition = TranslationEdition::query()->create([
            'public_id' => (string) Str::uuid(),
            'locale_id' => $tr->id,
            'work_edition_id' => $workEdition->id,
            'code' => 'tr-muslim-davudoglu',
            'kind' => 'licensed',
            'title' => 'Sahih-i Müslim Tercüme ve Şerhi',
            'license_id' => $ccBy->id,
            'source_citation_id' => null,
            'state' => 'published',
        ]);

        $linkedCredits = $contributors->resolveForTranslationEdition($linkedEdition);
        $this->assertCount(1, $linkedCredits['authors']);
        $this->assertSame('İmam Müslim', $linkedCredits['authors'][0]['display_name']);
        $this->assertCount(1, $linkedCredits['contributors']);
        $this->assertSame('A. Davudoğlu', $linkedCredits['contributors'][0]['display_name']);

        // 2) Independent digital/community edition (work_edition_id NULL + missing citation + multi-role)
        $independentEdition = TranslationEdition::query()->create([
            'public_id' => (string) Str::uuid(),
            'locale_id' => $tr->id,
            'work_edition_id' => null,
            'code' => 'ehd-tr-community',
            'kind' => 'community',
            'title' => 'E-Hadis Açık Türkçe Çevirisi',
            'license_id' => $ccBy->id,
            'source_citation_id' => null,
            'state' => 'published',
        ]);

        $contributors->assignTranslationEditionContributor($independentEdition, $translator, 'translator', 1, null, null, 'verified');
        $contributors->assignTranslationEditionContributor($independentEdition, $translator, 'editor', 2, 'Baş Editör Davudoğlu', null, 'verified');

        $independentCredits = $contributors->resolveForTranslationEdition($independentEdition);
        $this->assertSame([], $independentCredits['authors']);
        $this->assertCount(2, $independentCredits['contributors']);
        $this->assertSame(['translator', 'editor'], array_column($independentCredits['contributors'], 'role_code'));

        // Draft edition MUST NOT leak into public catalog.
        TranslationEdition::query()->create([
            'public_id' => (string) Str::uuid(),
            'locale_id' => $tr->id,
            'work_edition_id' => null,
            'code' => 'ehd-tr-secret-draft',
            'kind' => 'community',
            'title' => 'Gizli Taslak Edisyon',
            'license_id' => $ccBy->id,
            'state' => 'draft',
        ]);

        // Outbox worker populates Redis catalog without any HTTP reader request.
        Artisan::call('ehadis:projection:work', ['--once' => true]);

        $store = app(ReadModelStore::class);
        $report = QueryCounter::measure(fn () => $store->atomicReadFull('edition_catalog', $tr->id, 'tr', 'locale'));
        $report->assertZeroSql();

        $catalog = $report->result();
        $this->assertTrue($catalog->isHit());
        $this->assertStringContainsString('tr-muslim-davudoglu', $catalog->body);
        $this->assertStringContainsString('ehd-tr-community', $catalog->body);
        $this->assertStringNotContainsString('ehd-tr-secret-draft', $catalog->body);
    }

    public function test_composite_fk_bidirectional_trigger_and_duplicate_pk_constraints_reject_invalid_writes(): void
    {
        (new LocaleSeeder)->run();
        (new LicenseSeeder)->run();
        (new ContributorRoleSeeder)->run();

        $tr = Locale::query()->where('code', 'tr')->firstOrFail();
        $en = Locale::query()->where('code', 'en')->firstOrFail();
        $ccBy = License::query()->where('code', 'CC-BY-4.0')->firstOrFail();

        $person = Person::query()->create([
            'public_id' => (string) Str::uuid(),
            'display_name_fallback' => 'Test Contributor',
            'identity_state' => 'verified',
        ]);
        $work = Work::query()->create([
            'public_id' => (string) Str::uuid(),
            'original_title' => 'Test Work',
            'publication_state' => 'published',
        ]);
        $trWorkEdition = WorkEdition::query()->create([
            'public_id' => (string) Str::uuid(),
            'work_id' => $work->id,
            'locale_id' => $tr->id,
            'edition_label' => 'TR Edition',
            'state' => 'published',
        ]);
        $translatorRole = ContributorRole::query()->where('code', 'translator')->firstOrFail();

        // 1) Mismatched locale between work_edition (tr) and translation_edition (en) -> composite FK rejection
        try {
            TranslationEdition::query()->create([
                'public_id' => (string) Str::uuid(),
                'locale_id' => $en->id,
                'work_edition_id' => $trWorkEdition->id,
                'code' => 'bad-locale-link',
                'kind' => 'licensed',
                'title' => 'Mismatched Locale',
                'license_id' => $ccBy->id,
                'state' => 'draft',
            ]);
            $this->fail('Expected composite FK(work_edition_id, locale_id) violation.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        // 2) Linked edition (work_edition_id NOT NULL) rejects direct contributor insert via DB trigger
        $linked = TranslationEdition::query()->create([
            'public_id' => (string) Str::uuid(),
            'locale_id' => $tr->id,
            'work_edition_id' => $trWorkEdition->id,
            'code' => 'linked-tr',
            'kind' => 'licensed',
            'title' => 'Linked Edition',
            'license_id' => $ccBy->id,
            'state' => 'published',
        ]);

        try {
            TranslationEditionContributor::query()->create([
                'edition_id' => $linked->id,
                'person_id' => $person->id,
                'role_id' => $translatorRole->id,
                'credit_order' => 1,
                'review_state' => 'verified',
            ]);
            $this->fail('Expected DB trigger rejection inserting direct contributor on linked translation_edition.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('Cannot attach direct contributors', $e->getMessage());
        }

        // 3) Independent edition with direct contributor rejects setting work_edition_id via DB trigger
        $independent = TranslationEdition::query()->create([
            'public_id' => (string) Str::uuid(),
            'locale_id' => $tr->id,
            'work_edition_id' => null,
            'code' => 'indep-tr',
            'kind' => 'community',
            'title' => 'Independent Edition',
            'license_id' => $ccBy->id,
            'state' => 'published',
        ]);

        TranslationEditionContributor::query()->create([
            'edition_id' => $independent->id,
            'person_id' => $person->id,
            'role_id' => $translatorRole->id,
            'credit_order' => 1,
            'review_state' => 'verified',
        ]);

        try {
            DB::table('translation_editions')
                ->where('id', $independent->id)
                ->update(['work_edition_id' => $trWorkEdition->id]);
            $this->fail('Expected DB trigger rejection setting work_edition_id when direct contributors exist.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('Cannot set work_edition_id', $e->getMessage());
        }

        // 4) Duplicate PK (edition_id, person_id, role_id) rejected
        try {
            TranslationEditionContributor::query()->create([
                'edition_id' => $independent->id,
                'person_id' => $person->id,
                'role_id' => $translatorRole->id,
                'credit_order' => 2,
                'review_state' => 'verified',
            ]);
            $this->fail('Expected composite PK violation.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_translation_edition_migration_supports_clean_rollback_and_forward(): void
    {
        $this->assertSame(0, Artisan::call('migrate:rollback', [
            '--database' => 'pgsql_direct',
            '--step' => 1,
            '--force' => true,
        ]));

        $this->assertSame(0, Artisan::call('migrate', [
            '--database' => 'pgsql_direct',
            '--force' => true,
        ]));
    }
}
