<?php

declare(strict_types=1);

namespace Tests\Integration\Work;

use App\Models\ContributorRole;
use App\Models\Locale;
use App\Models\SourceCitation;
use App\Models\Work;
use App\Models\WorkEdition;
use App\Models\WorkSection;
use App\Models\WorkTitle;
use App\Services\ContributorService;
use App\Services\PersonService;
use Database\Seeders\ContributorRoleSeeder;
use Database\Seeders\LocaleSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\Integration\IntegrationTestCase;
use Tests\Integration\UsesCommittedDatabase;
use Tests\Support\QueryCounter;

class WorkAndContributorTest extends IntegrationTestCase
{
    use UsesCommittedDatabase;

    public function test_minimal_work_and_empty_source_citation_succeed(): void
    {
        $work = Work::query()->create([
            'original_title' => 'Kitâbu’l-İlm',
            'work_type' => null,
            'primary_language_id' => null,
        ]);

        $title = WorkTitle::query()->create([
            'work_id' => $work->id,
            'locale_id' => null,
            'title' => 'Kitâbu’l-İlm',
            'title_type' => 'known',
        ]);

        $citation = SourceCitation::query()->create([]);

        $this->assertNull($work->primary_language_id);
        $this->assertNull($title->locale_id);
        $this->assertNull($citation->work_id);
    }

    public function test_bibliography_fixture_resolves_edition_credits_without_cross_edition_leakage(): void
    {
        (new LocaleSeeder)->run();
        (new ContributorRoleSeeder)->run();
        (new ContributorRoleSeeder)->run();

        $this->assertSame(13, ContributorRole::query()->count());

        $trId = Locale::query()->where('code', 'tr')->value('id');
        $enId = Locale::query()->where('code', 'en')->value('id');
        $arId = Locale::query()->where('code', 'ar')->value('id');

        /** @var PersonService $persons */
        $persons = app(PersonService::class);
        /** @var ContributorService $contributors */
        $contributors = app(ContributorService::class);

        $x = $persons->createMinimalPerson('Alim X');
        $z = $persons->createMinimalPerson('Alim Z');
        $y = $persons->createMinimalPerson('Muhakkik Y');
        $m = $persons->createMinimalPerson('Muhakkik M');
        $t = $persons->createMinimalPerson('Mütercim T');
        $u = $persons->createMinimalPerson('Mütercim U');
        $v = $persons->createMinimalPerson('Translator V');

        $work = Work::query()->create(['original_title' => 'Eser A', 'primary_language_id' => $arId]);

        $contributors->assignWorkAuthor($work, $x, 'author', 1);
        $contributors->assignWorkAuthor($work, $z, 'author', 2);

        $editionAr = WorkEdition::query()->create(['work_id' => $work->id, 'locale_id' => $arId, 'edition_label' => '2. Baskı']);
        $editionTr = WorkEdition::query()->create(['work_id' => $work->id, 'locale_id' => $trId, 'edition_label' => 'TR Baskısı']);
        $editionEn = WorkEdition::query()->create(['work_id' => $work->id, 'locale_id' => $enId, 'edition_label' => 'EN Edition']);

        $contributors->assignEditionContributor($editionAr, $y, 'reviser', 1);
        $contributors->assignEditionContributor($editionAr, $m, 'critical_editor', 2);

        $contributors->assignEditionContributor($editionTr, $t, 'translator', 1);
        $contributors->assignEditionContributor($editionTr, $u, 'translator', 2);
        $contributors->assignEditionContributor($editionTr, $y, 'editor', 3, 'Editör Y (Künye)');

        $contributors->assignEditionContributor($editionEn, $v, 'translator', 1);

        $queryReport = QueryCounter::measure(static fn (): array => $contributors->resolveCredits($work, $editionTr));
        $queryReport->assertQueryCountLessThanOrEqual(3);

        /** @var array{by_role: array<string, list<array{display_name: string}>>} $trCredits */
        $trCredits = $queryReport->result();

        $this->assertSame(['Alim X', 'Alim Z'], array_column($trCredits['by_role']['author'], 'display_name'));
        $this->assertSame(['Mütercim T', 'Mütercim U'], array_column($trCredits['by_role']['translator'], 'display_name'));
        $this->assertSame(['Editör Y (Künye)'], array_column($trCredits['by_role']['editor'], 'display_name'));
        $this->assertArrayNotHasKey('reviser', $trCredits['by_role']);
        $this->assertArrayNotHasKey('critical_editor', $trCredits['by_role']);

        $arCredits = $contributors->resolveCredits($work, $editionAr);
        $this->assertSame(['Muhakkik Y'], array_column($arCredits['by_role']['reviser'], 'display_name'));
        $this->assertSame(['Muhakkik M'], array_column($arCredits['by_role']['critical_editor'], 'display_name'));
        $this->assertArrayNotHasKey('translator', $arCredits['by_role']);
    }

    public function test_enforces_scope_hierarchy_cycle_and_person_citation_fk_constraints(): void
    {
        (new ContributorRoleSeeder)->run();

        /** @var PersonService $persons */
        $persons = app(PersonService::class);
        /** @var ContributorService $contributors */
        $contributors = app(ContributorService::class);

        $person = $persons->createMinimalPerson('Kişi');
        $work1 = Work::query()->create(['original_title' => 'Eser 1']);
        $work2 = Work::query()->create(['original_title' => 'Eser 2']);
        $edition1 = WorkEdition::query()->create(['work_id' => $work1->id]);
        $edition2 = WorkEdition::query()->create(['work_id' => $work2->id]);

        // Assigning edition-only role (translator) to work_authors must be rejected by service and DB trigger.
        $serviceCaught = false;
        try {
            $contributors->assignWorkAuthor($work1, $person, 'translator');
        } catch (InvalidArgumentException) {
            $serviceCaught = true;
        }
        $this->assertTrue($serviceCaught);

        $translatorRoleId = ContributorRole::query()->where('code', 'translator')->value('id');
        $direct = DB::connection('pgsql_direct');
        $triggerScopeCaught = false;
        try {
            $direct->insert(
                'INSERT INTO work_authors (work_id, person_id, role_id) VALUES (?, ?, ?)',
                [$work1->id, $person->id, $translatorRoleId]
            );
        } catch (QueryException $e) {
            $triggerScopeCaught = true;
            $this->assertSame('P0001', (string) $e->getCode());
        }
        $this->assertTrue($triggerScopeCaught);

        // Mismatched (work_id, edition_id) on source_citations must be rejected.
        $citationMismatchCaught = false;
        try {
            SourceCitation::query()->create([
                'work_id' => $work1->id,
                'edition_id' => $edition2->id,
            ]);
        } catch (QueryException $e) {
            $citationMismatchCaught = true;
            $this->assertSame('P0001', (string) $e->getCode());
        }
        $this->assertTrue($citationMismatchCaught);

        // work_sections A -> B -> A cycle must be rejected.
        $secA = WorkSection::query()->create(['work_id' => $work1->id, 'section_type' => 'book', 'title' => 'A']);
        $secB = WorkSection::query()->create(['work_id' => $work1->id, 'parent_id' => $secA->id, 'section_type' => 'chapter', 'title' => 'B']);
        $sectionCycleCaught = false;
        try {
            $secA->update(['parent_id' => $secB->id]);
        } catch (QueryException $e) {
            $sectionCycleCaught = true;
            $this->assertSame('P0001', (string) $e->getCode());
        }
        $this->assertTrue($sectionCycleCaught);

        // work_edition_relations A -> B -> A lineage cycle must be rejected.
        $direct->insert(
            'INSERT INTO work_edition_relations (from_edition_id, to_edition_id, relation_type) VALUES (?, ?, ?)',
            [$edition1->id, $edition2->id, 'translation_of']
        );
        $lineageCycleCaught = false;
        try {
            $direct->insert(
                'INSERT INTO work_edition_relations (from_edition_id, to_edition_id, relation_type) VALUES (?, ?, ?)',
                [$edition2->id, $edition1->id, 'revision_of']
            );
        } catch (QueryException $e) {
            $lineageCycleCaught = true;
            $this->assertSame('P0001', (string) $e->getCode());
        }
        $this->assertTrue($lineageCycleCaught);

        // person_names.citation_id FK enforces ON DELETE RESTRICT against source_citations.
        $validCitation = SourceCitation::query()->create(['work_id' => $work1->id, 'edition_id' => $edition1->id]);
        $persons->addName($person, 'Künye Adı', citationId: $validCitation->id);

        $fkRestrictCaught = false;
        try {
            $direct->delete('DELETE FROM source_citations WHERE id = ?', [$validCitation->id]);
        } catch (QueryException $e) {
            $fkRestrictCaught = true;
            $this->assertSame('23503', (string) $e->getCode());
        }
        $this->assertTrue($fkRestrictCaught);
    }

    public function test_works_migrations_support_clean_rollback_and_forward(): void
    {
        $this->assertSame(0, Artisan::call('migrate:rollback', [
            '--database' => 'pgsql_direct',
            '--step' => 2,
            '--force' => true,
        ]));

        $this->assertSame(0, Artisan::call('migrate', [
            '--database' => 'pgsql_direct',
            '--force' => true,
        ]));
    }
}
