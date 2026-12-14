<?php

declare(strict_types=1);

namespace Tests\Integration\Import;

use App\Models\Hadith;
use App\Models\HadithGroupMember;
use App\Models\HadithRelation;
use App\Models\ImportIssue;
use App\Models\Locale;
use App\Models\NarrationRelation;
use App\Services\Import\ArabicOffsetValidator;
use App\Services\Import\ImportPipeline;
use App\Services\Import\SourceRegistryService;
use App\Services\ReadModel\ProjectionWorker;
use App\Services\ReadModel\ReadModelPayload;
use App\Services\ReadModel\ReadModelStore;
use App\Support\GlobalHadithNumberGenerator;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use SQLite3;
use Tests\Integration\IntegrationTestCase;
use Tests\Integration\UsesCommittedDatabase;

class MeaningGroupImportTest extends IntegrationTestCase
{
    use UsesCommittedDatabase;

    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();

        Redis::connection('cache')->flushdb();
        Redis::connection('state')->flushdb();

        $this->tempDir = sys_get_temp_dir().'/ehadis-groups-'.bin2hex(random_bytes(4));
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

    public function test_imports_candidate_meaning_groups_quarantines_orphans_and_warms_redis(): void
    {
        Locale::query()->create(['code' => 'ar', 'name' => 'Arabic', 'direction' => 'rtl', 'enabled' => true]);

        $path = $this->tempDir.'/groups.sqlite';
        $db = new SQLite3($path, SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE);
        try {
            $db->exec('CREATE TABLE books (id INTEGER PRIMARY KEY, name TEXT, author_no INTEGER, author_name TEXT, author_death_year INTEGER, city TEXT, dar TEXT, tabaa TEXT, tasnif_no INTEGER, tasnif TEXT, hadith_qty INTEGER)');
            $db->exec('CREATE TABLE hadiths (id INTEGER PRIMARY KEY, book_id INTEGER, no_inbook TEXT, page_no TEXT, type_no INTEGER, type TEXT, matn_no INTEGER, matn TEXT, group_id INTEGER, takhrij INTEGER, taraf_nass TEXT, nass TEXT, matn_start INTEGER, matn_end INTEGER)');
            $db->exec('CREATE TABLE meaning_groups (id INTEGER PRIMARY KEY, taraf_id INTEGER, is_qudsi INTEGER, matn_no INTEGER, sahaba_qty INTEGER, repeat_qty INTEGER, nass TEXT)');

            $db->exec("INSERT INTO books VALUES (1, 'صحيح البخاري', 1, 'البخاري', 256, NULL, NULL, NULL, 1, 'صحاح', 2)");
            $db->exec("INSERT INTO hadiths VALUES (101, 1, '1', '1', 1, 'مرفوع', 0, 'صحيح', 77, 1, NULL, 'إنما الأعمال بالنيات', 0, 20)");
            $db->exec("INSERT INTO hadiths VALUES (205, 1, '54', '10', 1, 'مرفوع', 0, 'صحيح', 77, 1, NULL, 'الأعمال بالنية', 0, 14)");

            // 77: Valid candidate group with 2 member narrations
            $db->exec("INSERT INTO meaning_groups VALUES (77, 77, 0, 0, 1, 2, 'إنما الأعمال بالنيات')");
            // 88: Orphan group (declares repeat_qty=3, but 0 resolved narrations) -> quarantine
            $db->exec("INSERT INTO meaning_groups VALUES (88, 88, 0, 0, 1, 3, 'مجموعة يتيمة')");
            // 99: Empty group (repeat_qty=0, 0 members) -> missing_optional counter, NOT fabricated
            $db->exec("INSERT INTO meaning_groups VALUES (99, 99, 0, 0, 0, 0, 'مجموعة فارغة')");
        } finally {
            $db->close();
        }

        $reg = app(SourceRegistryService::class)->register(
            sourceKey: 'hadith-kg',
            externalVersion: 'groups-v1',
            sha256: (string) hash_file('sha256', $path),
            rawUri: $path,
            manifest: ['offset_convention' => ['detected' => ArabicOffsetValidator::UNIT_CODEPOINTS]],
        );

        $pipeline = app(ImportPipeline::class);
        $pipeline->execute($reg['source_version'], $path, ['step' => 'books']);
        $pipeline->execute($reg['source_version'], $path, ['step' => 'hadiths']);
        $report = $pipeline->execute($reg['source_version'], $path, ['step' => 'meaning_groups']);

        $this->assertSame('completed_with_issues', $report['state']);
        $this->assertSame(1, $report['steps']['meaning_groups']['inserted']);
        $this->assertSame(1, $report['steps']['meaning_groups']['quarantined']);
        $this->assertSame(1, $report['steps']['meaning_groups']['missing_optional']);
        $this->assertSame(1, ImportIssue::query()->where('run_id', $report['run_id'])->where('code', 'orphan_meaning_group')->count());

        $hadith = Hadith::query()->firstOrFail();
        $this->assertStringStartsWith('EHD-', $hadith->global_number);
        $this->assertSame('candidate_group', $hadith->completeness);

        // All group members MUST be marked candidate, NEVER auto-verified (§2.1).
        $members = HadithGroupMember::query()->where('hadith_id', $hadith->id)->get();
        $this->assertCount(2, $members);
        foreach ($members as $m) {
            $this->assertSame('candidate', $m->review_state);
            $this->assertSame('candidate_member', $m->relation_type);
        }

        $this->assertSame(1, NarrationRelation::query()->where('relation_type', 'meaning_group_candidate')->count());

        // No-reader auto-warm for hadith group
        app(ProjectionWorker::class)->runOnce(100);
        $read = app(ReadModelStore::class)->atomicReadFull('hadith', $hadith->id, 'global', 'detail');
        $this->assertSame(ReadModelPayload::STATUS_HIT, $read->status);
    }

    public function test_hadith_relations_reject_self_link_and_trigger_bidirectional_redis_warm(): void
    {
        $h1 = Hadith::query()->create([
            'public_id' => (string) Str::uuid(),
            'global_number' => GlobalHadithNumberGenerator::next('pgsql'),
            'state' => 'published',
            'completeness' => 'partial',
            'revision' => 1,
        ]);

        $h2 = Hadith::query()->create([
            'public_id' => (string) Str::uuid(),
            'global_number' => GlobalHadithNumberGenerator::next('pgsql'),
            'state' => 'published',
            'completeness' => 'partial',
            'revision' => 1,
        ]);

        // Self-link must violate CHECK constraint.
        try {
            HadithRelation::query()->create([
                'from_hadith_id' => $h1->id,
                'to_hadith_id' => $h1->id,
                'relation_type' => 'same_meaning',
                'review_state' => 'candidate',
            ]);
            $this->fail('Self-link in hadith_relations must violate CHECK.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('23514', (string) $e->getCode());
        }

        // First warm both hadiths.
        app(ProjectionWorker::class)->runOnce(100);
        $store = app(ReadModelStore::class);
        $r1Before = $store->atomicReadFull('hadith', $h1->id, 'global', 'detail');
        $r2Before = $store->atomicReadFull('hadith', $h2->id, 'global', 'detail');
        $this->assertSame(ReadModelPayload::STATUS_HIT, $r1Before->status);
        $this->assertSame(ReadModelPayload::STATUS_HIT, $r2Before->status);

        // Add relation h1 -> h2; ProjectionWorker MUST update BOTH h1 and h2 in Redis!
        HadithRelation::query()->create([
            'from_hadith_id' => $h1->id,
            'to_hadith_id' => $h2->id,
            'relation_type' => 'same_meaning',
            'review_state' => 'candidate',
        ]);

        app(ProjectionWorker::class)->runOnce(100);
        $r1After = $store->atomicReadFull('hadith', $h1->id, 'global', 'detail');
        $r2After = $store->atomicReadFull('hadith', $h2->id, 'global', 'detail');

        $this->assertGreaterThan($r1Before->revision, $r1After->revision);
        $this->assertGreaterThan($r2Before->revision, $r2After->revision);
        $this->assertStringContainsString('same_meaning', $r1After->body);
        $this->assertStringContainsString('same_meaning', $r2After->body);
    }
}
