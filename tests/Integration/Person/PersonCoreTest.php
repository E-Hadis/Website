<?php

declare(strict_types=1);

namespace Tests\Integration\Person;

use App\Models\DataSource;
use App\Models\Person;
use App\Models\PersonRoleType;
use App\Models\RawRecord;
use App\Models\SourceVersion;
use App\Services\PersonService;
use Database\Seeders\LocaleSeeder;
use Database\Seeders\PersonRoleTypeSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Integration\IntegrationTestCase;
use Tests\Integration\UsesCommittedDatabase;

class PersonCoreTest extends IntegrationTestCase
{
    use UsesCommittedDatabase;

    public function test_minimal_person_contract_allows_null_canonical_ar_and_null_locale(): void
    {
        $source = DataSource::query()->create(['key' => 'hadith-kg', 'name' => 'Hadith-KG', 'trust_status' => 'approved']);
        $version = SourceVersion::query()->create([
            'source_id' => $source->id,
            'external_version' => '1.0',
            'sha256' => str_repeat('a', 64),
            'retrieved_at' => now(),
        ]);
        $raw = RawRecord::query()->create([
            'source_version_id' => $version->id,
            'source_table' => 'rawis',
            'source_key' => 'rawi-42',
            'raw_json' => ['name' => 'Ebû Hüreyre'],
            'content_hash' => str_repeat('b', 64),
        ]);

        /** @var PersonService $service */
        $service = app(PersonService::class);

        $person = $service->createMinimalPerson(
            name: 'Ebû Hüreyre',
            localeCode: null,
            canonicalNameAr: null,
            isStub: true,
            rawRecordId: $raw->id,
        );

        $this->assertNull($person->canonical_name_ar);
        $this->assertTrue($person->is_stub);
        $this->assertSame('stub', $person->identity_state);
        $this->assertSame('Ebû Hüreyre', $person->display_name_fallback);

        $found = $service->findByPublicId($person->public_id);
        $this->assertNotNull($found);
        $this->assertCount(1, $found->names);
        $this->assertNull($found->names[0]->locale_id);
        $this->assertSame('ebu hureyre', $found->names[0]->normalized_name);
    }

    public function test_same_name_never_auto_merges_and_single_person_can_hold_multiple_roles(): void
    {
        (new LocaleSeeder)->run();
        (new PersonRoleTypeSeeder)->run();
        (new PersonRoleTypeSeeder)->run();

        $this->assertSame(9, PersonRoleType::query()->count());

        /** @var PersonService $service */
        $service = app(PersonService::class);

        $p1 = $service->createMinimalPerson(name: 'Ahmed b. Hanbel', isStub: true);
        $p2 = $service->createMinimalPerson(name: 'Ahmed b. Hanbel', isStub: true);

        $this->assertNotSame($p1->id, $p2->id);
        $this->assertSame(2, Person::query()->count());

        $service->assignRole($p1, 'narrator');
        $service->assignRole($p1, 'author');
        $service->assignRole($p1, 'reciter');

        $reloaded = $service->findByPublicId($p1->public_id);
        $this->assertNotNull($reloaded);
        $this->assertCount(3, $reloaded->roles);

        // Partial unique index on (person_id, role_type_id) WHERE citation_id IS NULL must reject raw duplicates.
        $narratorTypeId = PersonRoleType::query()->where('code', 'narrator')->value('id');
        $dupCaught = false;
        try {
            DB::connection('pgsql_direct')->insert(
                'INSERT INTO person_roles (person_id, role_type_id, citation_id) VALUES (?, ?, NULL)',
                [$p1->id, $narratorTypeId]
            );
        } catch (QueryException $e) {
            $dupCaught = true;
            $this->assertSame('23505', (string) $e->getCode());
        }
        $this->assertTrue($dupCaught);

        // Deleting a referenced person must violate ON DELETE RESTRICT.
        $restrictCaught = false;
        try {
            DB::connection('pgsql_direct')->delete('DELETE FROM persons WHERE id = ?', [$p1->id]);
        } catch (QueryException $e) {
            $restrictCaught = true;
            $this->assertSame('23503', (string) $e->getCode());
        }
        $this->assertTrue($restrictCaught);
    }

    public function test_persons_migration_supports_clean_rollback_and_forward(): void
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
