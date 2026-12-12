<?php

declare(strict_types=1);

namespace Tests\Integration\Import;

use App\Models\ImportMapping;
use App\Models\Locale;
use App\Models\OutboxEvent;
use App\Models\Person;
use App\Models\PersonBiography;
use App\Models\PersonDateAssertion;
use App\Models\PersonIdentityCandidate;
use App\Models\PersonRelationship;
use App\Services\Import\ArabicOffsetValidator;
use App\Services\Import\ImportPipeline;
use App\Services\Import\Mappers\PersonIdentityCandidateDetector;
use App\Services\Import\SourceRegistryService;
use App\Services\ReadModel\ProjectionWorker;
use App\Services\ReadModel\ReadModelPayload;
use App\Services\ReadModel\ReadModelStore;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use SQLite3;
use Tests\Integration\IntegrationTestCase;
use Tests\Integration\UsesCommittedDatabase;

class PersonEnrichmentImportTest extends IntegrationTestCase
{
    use UsesCommittedDatabase;

    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();

        Redis::connection('cache')->flushdb();
        Redis::connection('state')->flushdb();

        $this->tempDir = sys_get_temp_dir().'/ehadis-persons-'.bin2hex(random_bytes(4));
        if (! is_dir($this->tempDir)) {
            mkdir($this->tempDir, 0775, true);
        }
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tempDir)) {
            foreach (scandir($this->tempDir) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                @unlink($this->tempDir.'/'.$entry);
            }
            @rmdir($this->tempDir);
        }

        parent::tearDown();
    }

    public function test_stub_person_imports_without_empty_subtables_and_same_name_rawi_alem_creates_candidate_only(): void
    {
        Locale::query()->create(['code' => 'ar', 'name' => 'Arabic', 'direction' => 'rtl', 'enabled' => true]);

        $path = $this->tempDir.'/rawis_alems.sqlite';
        $db = new SQLite3($path, SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE);
        try {
            $db->exec('CREATE TABLE rawis (id INTEGER PRIMARY KEY, name TEXT, nickname TEXT, rank_no INTEGER, rank TEXT, tabaka INTEGER, birth_year INTEGER, birth_year_raw TEXT, death_year INTEGER, death_year_raw TEXT, profession TEXT, nasab TEXT, iqama TEXT, death_place TEXT, is_stub INTEGER)');
            $db->exec('CREATE TABLE alems (id INTEGER PRIMARY KEY, name TEXT, nickname TEXT, shuhra TEXT, laqab TEXT, tabaka INTEGER, death_year INTEGER, rank_no INTEGER, rank TEXT, aqwal_qty INTEGER, notes TEXT)');

            // Minimal stub rawi: only name, no dates, no places, no bio
            $db->exec("INSERT INTO rawis VALUES (9912, 'Hammad', '', 0, NULL, 0, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1)");
            // Same-name rawi & alem (Malik ibn Anas) -> MUST NOT auto-merge!
            $db->exec("INSERT INTO rawis VALUES (101, 'مالك بن أنس', 'أبو عبد الله', 1, 'ثقة ثبت', 7, 93, '93', 179, '179', NULL, NULL, 'المدينة', 'المدينة', 0)");
            $db->exec("INSERT INTO alems VALUES (202, 'مالك بن أنس', 'أبو عبد الله', 'الإمام مالك', NULL, 7, 179, 1, 'إمام', 100, 'إمام دار الهجرة')");
        } finally {
            $db->close();
        }

        $reg = app(SourceRegistryService::class)->register(
            sourceKey: 'hadith-kg',
            externalVersion: 'persons-v1',
            sha256: (string) hash_file('sha256', $path),
            rawUri: $path,
            manifest: ['offset_convention' => ['detected' => ArabicOffsetValidator::UNIT_CODEPOINTS]],
        );

        $pipeline = app(ImportPipeline::class);
        $rawiReport = $pipeline->execute($reg['source_version'], $path, ['step' => 'rawis']);
        $alemReport = $pipeline->execute($reg['source_version'], $path, ['step' => 'alems']);

        $this->assertSame(2, $rawiReport['steps']['rawis']['inserted']);
        $this->assertSame(1, $rawiReport['steps']['rawis']['unresolved_identity']);
        $this->assertSame(1, $alemReport['steps']['alems']['inserted']);

        // 3 distinct persons (NO auto-merge between rawi 101 and alem 202!).
        $this->assertSame(3, Person::query()->count());
        $this->assertSame(2, ImportMapping::query()->where('source_table', 'rawis')->count());
        $this->assertSame(1, ImportMapping::query()->where('source_table', 'alems')->count());

        // Stub person has canonical_name_ar = NULL and 0 date/bio sub-rows.
        $stubMapping = ImportMapping::query()->where('source_table', 'rawis')->where('external_id', '9912')->firstOrFail();
        $stub = Person::query()->findOrFail($stubMapping->target_id);
        $this->assertTrue($stub->is_stub);
        $this->assertNull($stub->canonical_name_ar);
        $this->assertSame(0, PersonDateAssertion::query()->where('person_id', $stub->id)->count());
        $this->assertSame(0, PersonBiography::query()->where('person_id', $stub->id)->count());

        // Candidate detector creates 1 pending candidate row and emits 0 public outbox events.
        $outboxBeforeCandidates = OutboxEvent::query()->count();
        $detected = app(PersonIdentityCandidateDetector::class)->detectRawiAlemCandidates($reg['data_source']->id);
        $this->assertSame(1, $detected);
        $this->assertSame($outboxBeforeCandidates, OutboxEvent::query()->count());

        $candidate = PersonIdentityCandidate::query()->firstOrFail();
        $this->assertSame('pending', $candidate->decision);
        $this->assertLessThan($candidate->person_b_id, $candidate->person_a_id);
        $this->assertSame('0.8500', $candidate->confidence);

        // No-reader auto-warm: ProjectionWorker warms Redis for verified imported person without HTTP GET.
        $malikMapping = ImportMapping::query()->where('source_table', 'rawis')->where('external_id', '101')->firstOrFail();
        app(ProjectionWorker::class)->runOnce(100);
        $read = app(ReadModelStore::class)->atomicReadFull('person', $malikMapping->target_id, 'global', 'detail');
        $this->assertSame(ReadModelPayload::STATUS_HIT, $read->status);
    }

    public function test_enrichment_constraints_reject_self_link_and_restrict_delete_on_biography(): void
    {
        $p1 = Person::query()->create([
            'canonical_name_ar' => 'سفيان الثوري',
            'display_name_fallback' => 'سفيان الثوري',
            'is_stub' => false,
            'identity_state' => 'verified',
        ]);

        PersonBiography::query()->create([
            'person_id' => $p1->id,
            'locale_id' => null,
            'text' => 'أمير المؤمنين في الحديث',
            'revision' => 1,
            'review_state' => 'verified',
        ]);

        // Self-link in person_relationships must fail DB CHECK.
        try {
            PersonRelationship::query()->create([
                'from_person_id' => $p1->id,
                'to_person_id' => $p1->id,
                'relationship_type' => 'teacher',
                'origin' => 'biographical',
                'review_state' => 'verified',
            ]);
            $this->fail('Self-link in person_relationships must violate CHECK constraint.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('23514', (string) $e->getCode());
        }

        // ON DELETE RESTRICT must block deleting a person that has a biography.
        try {
            DB::connection('pgsql_direct')->table('persons')->where('id', $p1->id)->delete();
            $this->fail('Deleting person with biography must violate ON DELETE RESTRICT.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('23503', (string) $e->getCode());
        }
    }
}
