<?php

declare(strict_types=1);

namespace Tests\Integration\Import;

use App\Models\ImportIssue;
use App\Models\ImportMapping;
use App\Models\Locale;
use App\Models\NumberingScheme;
use App\Models\OutboxEvent;
use App\Models\Work;
use App\Models\WorkEdition;
use App\Services\Import\ArabicOffsetValidator;
use App\Services\Import\ImportPipeline;
use App\Services\Import\Mappers\BookAuthorLinker;
use App\Services\Import\SourceRegistryService;
use App\Services\ReadModel\ProjectionWorker;
use App\Services\ReadModel\ReadModelPayload;
use App\Services\ReadModel\ReadModelStore;
use Database\Seeders\ContributorRoleSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use SQLite3;
use Tests\Integration\IntegrationTestCase;
use Tests\Integration\UsesCommittedDatabase;

class BookImportTest extends IntegrationTestCase
{
    use UsesCommittedDatabase;

    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();

        Redis::connection('cache')->flushdb();
        Redis::connection('state')->flushdb();

        $this->tempDir = sys_get_temp_dir().'/ehadis-books-'.bin2hex(random_bytes(4));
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

    public function test_imports_full_and_minimal_books_quarantines_empty_title_and_auto_warms_redis(): void
    {
        Locale::query()->create(['code' => 'ar', 'name' => 'Arabic', 'direction' => 'rtl', 'enabled' => true]);

        $path = $this->tempDir.'/books.sqlite';
        $db = new SQLite3($path, SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE);
        try {
            $db->exec('CREATE TABLE books (id INTEGER PRIMARY KEY, name TEXT, author_no INTEGER, author_name TEXT, author_death_year INTEGER, city TEXT, dar TEXT, tabaa TEXT, tasnif_no INTEGER, tasnif TEXT, hadith_qty INTEGER)');
            // 1: Full book with edition info
            $db->exec("INSERT INTO books VALUES (1, 'صحيح البخاري', 100, 'محمد بن إسماعيل البخاري', 256, 'القاهرة', 'دار طوق النجاة', 'الأولى', 1, 'صحاح', 7563)");
            // 2: Minimal book with ONLY title (no author, no edition, no city, no publisher)
            $db->exec("INSERT INTO books VALUES (2, 'مخطوط مجهول المؤلف', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 10)");
            // 3: Invalid book with empty title -> quarantine
            $db->exec("INSERT INTO books VALUES (3, '', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 0)");
        } finally {
            $db->close();
        }

        $reg = app(SourceRegistryService::class)->register(
            sourceKey: 'hadith-kg',
            externalVersion: 'books-v1',
            sha256: (string) hash_file('sha256', $path),
            rawUri: $path,
            manifest: ['offset_convention' => ['detected' => ArabicOffsetValidator::UNIT_CODEPOINTS]],
        );

        $pipeline = app(ImportPipeline::class);
        $report = $pipeline->execute($reg['source_version'], $path, ['step' => 'books', 'chunk_size' => 100]);

        $this->assertSame('completed_with_issues', $report['state']);
        $this->assertSame(2, $report['steps']['books']['inserted']);
        $this->assertSame(1, $report['steps']['books']['quarantined']);
        $this->assertSame(1, $report['steps']['books']['invalid_required']);
        $this->assertGreaterThanOrEqual(2, $report['steps']['books']['missing_optional']);

        $this->assertSame(2, Work::query()->count());
        // Only book #1 had edition metadata; book #2 must NOT get a fake empty work_editions row (§4.1.1).
        $this->assertSame(1, WorkEdition::query()->count());
        $this->assertSame(2, NumberingScheme::query()->count());
        $this->assertSame(1, ImportIssue::query()->where('run_id', $report['run_id'])->count());

        // Idempotent re-import produces 0 new works and 0 new outbox events.
        $outboxBefore = OutboxEvent::query()->count();
        $reReport = $pipeline->execute($reg['source_version'], $path, ['step' => 'books', 'chunk_size' => 100]);
        $this->assertSame(2, $reReport['steps']['books']['unchanged']);
        $this->assertSame(0, $reReport['steps']['books']['inserted']);
        $this->assertSame($outboxBefore, OutboxEvent::query()->count());

        // No-reader auto-warm: ProjectionWorker populates Redis for work without HTTP GET.
        app(ProjectionWorker::class)->runOnce(100);
        $firstWork = Work::query()->orderBy('id')->firstOrFail();
        $read = app(ReadModelStore::class)->atomicReadFull('work', $firstWork->id, 'global', 'detail');
        $this->assertSame(ReadModelPayload::STATUS_HIT, $read->status);
    }

    public function test_book_author_linker_links_only_verified_external_id_matches(): void
    {
        (new ContributorRoleSeeder)->run();
        Locale::query()->create(['code' => 'ar', 'name' => 'Arabic', 'direction' => 'rtl', 'enabled' => true]);

        $path = $this->tempDir.'/books_and_alems.sqlite';
        $db = new SQLite3($path, SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE);
        try {
            $db->exec('CREATE TABLE books (id INTEGER PRIMARY KEY, name TEXT, author_no INTEGER, author_name TEXT, author_death_year INTEGER, city TEXT, dar TEXT, tabaa TEXT, tasnif_no INTEGER, tasnif TEXT, hadith_qty INTEGER)');
            $db->exec('CREATE TABLE alems (id INTEGER PRIMARY KEY, name TEXT, nickname TEXT, shuhra TEXT, laqab TEXT, tabaka INTEGER, death_year INTEGER, rank_no INTEGER, rank TEXT, aqwal_qty INTEGER, notes TEXT)');
            $db->exec("INSERT INTO books VALUES (1, 'صحيح البخاري', 55, 'البخاري', 256, NULL, NULL, NULL, 1, 'صحاح', 100)");
            $db->exec("INSERT INTO alems VALUES (55, 'محمد بن إسماعيل البخاري', 'أبو عبد الله', 'البخاري', NULL, 11, 256, 1, 'إمام', 50, NULL)");
        } finally {
            $db->close();
        }

        $reg = app(SourceRegistryService::class)->register(
            sourceKey: 'hadith-kg',
            externalVersion: 'link-v1',
            sha256: (string) hash_file('sha256', $path),
            rawUri: $path,
            manifest: ['offset_convention' => ['detected' => ArabicOffsetValidator::UNIT_CODEPOINTS]],
        );

        $pipeline = app(ImportPipeline::class);
        $pipeline->execute($reg['source_version'], $path, ['step' => 'books']);
        $pipeline->execute($reg['source_version'], $path, ['step' => 'alems']);

        $linked = app(BookAuthorLinker::class)->linkByExternalAuthorNo($reg['data_source']->id);
        $this->assertSame(1, $linked);
        $this->assertSame(1, DB::table('work_authors')->count());
        $this->assertSame(1, ImportMapping::query()->where('source_table', 'books')->count());
    }
}
