<?php

declare(strict_types=1);

namespace Tests\Integration\Import;

use App\Models\HadithNarration;
use App\Models\HadithReference;
use App\Models\ImportIssue;
use App\Models\Locale;
use App\Models\NarrationText;
use App\Models\OutboxEvent;
use App\Services\Import\ArabicOffsetValidator;
use App\Services\Import\ImportPipeline;
use App\Services\Import\SourceRegistryService;
use Illuminate\Support\Facades\Redis;
use SQLite3;
use Tests\Integration\IntegrationTestCase;
use Tests\Integration\UsesCommittedDatabase;

class HadithNarrationImportTest extends IntegrationTestCase
{
    use UsesCommittedDatabase;

    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();

        Redis::connection('cache')->flushdb();
        Redis::connection('state')->flushdb();

        $this->tempDir = sys_get_temp_dir().'/ehadis-hadiths-'.bin2hex(random_bytes(4));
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

    public function test_imports_narrations_with_alphanumeric_ref_valid_offset_duplicate_hash_and_quarantines_bad_rows(): void
    {
        Locale::query()->create(['code' => 'ar', 'name' => 'Arabic', 'direction' => 'rtl', 'enabled' => true]);

        $path = $this->tempDir.'/hadiths.sqlite';
        $db = new SQLite3($path, SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE);
        try {
            $db->exec('CREATE TABLE books (id INTEGER PRIMARY KEY, name TEXT, author_no INTEGER, author_name TEXT, author_death_year INTEGER, city TEXT, dar TEXT, tabaa TEXT, tasnif_no INTEGER, tasnif TEXT, hadith_qty INTEGER)');
            $db->exec('CREATE TABLE hadiths (id INTEGER PRIMARY KEY, book_id INTEGER, no_inbook TEXT, page_no TEXT, type_no INTEGER, type TEXT, matn_no INTEGER, matn TEXT, group_id INTEGER, takhrij INTEGER, taraf_nass TEXT, nass TEXT, matn_start INTEGER, matn_end INTEGER)');

            $db->exec("INSERT INTO books VALUES (1, 'صحيح البخاري', 100, 'البخاري', 256, NULL, NULL, NULL, 1, 'صحاح', 2)");
            $db->exec("INSERT INTO books VALUES (2, 'صحيح مسلم', 101, 'مسلم', 261, NULL, NULL, NULL, 1, 'صحاح', 1)");

            $prefix = 'حَدَّثَنَا الحُمَيْدِيُّ قَالَ: ';
            $matn = 'إِنَّمَا الأَعْمَالُ بِالنِّيَّاتِ';
            $full = $prefix.$matn;
            $start = mb_strlen($prefix, 'UTF-8');
            $end = mb_strlen($full, 'UTF-8');

            $stmt = $db->prepare('INSERT INTO hadiths VALUES (:id, :book_id, :no_inbook, :page_no, 1, :type, 0, :grade, :group_id, NULL, NULL, :nass, :start, :end)');
            assert($stmt !== false);

            // 1: Full narration with alphanumeric reference "1907a" and valid unicode_codepoints offset
            $stmt->bindValue(':id', 1001, SQLITE3_INTEGER);
            $stmt->bindValue(':book_id', 1, SQLITE3_INTEGER);
            $stmt->bindValue(':no_inbook', '1907a', SQLITE3_TEXT);
            $stmt->bindValue(':page_no', '12', SQLITE3_TEXT);
            $stmt->bindValue(':type', 'مرفوع', SQLITE3_TEXT);
            $stmt->bindValue(':grade', 'صحيح', SQLITE3_TEXT);
            $stmt->bindValue(':group_id', 77, SQLITE3_INTEGER);
            $stmt->bindValue(':nass', $full, SQLITE3_TEXT);
            $stmt->bindValue(':start', $start, SQLITE3_INTEGER);
            $stmt->bindValue(':end', $end, SQLITE3_INTEGER);
            $stmt->execute();
            $stmt->reset();

            // 2: Identical text hash from a DIFFERENT book -> MUST remain a distinct hadith_narrations row (§4.4)
            $stmt->bindValue(':id', 1002, SQLITE3_INTEGER);
            $stmt->bindValue(':book_id', 2, SQLITE3_INTEGER);
            $stmt->bindValue(':no_inbook', '500', SQLITE3_TEXT);
            $stmt->bindValue(':page_no', '88', SQLITE3_TEXT);
            $stmt->bindValue(':type', 'مرفوع', SQLITE3_TEXT);
            $stmt->bindValue(':grade', 'صحيح', SQLITE3_TEXT);
            $stmt->bindValue(':group_id', 77, SQLITE3_INTEGER);
            $stmt->bindValue(':nass', $full, SQLITE3_TEXT);
            $stmt->bindValue(':start', $start, SQLITE3_INTEGER);
            $stmt->bindValue(':end', $end, SQLITE3_INTEGER);
            $stmt->execute();
            $stmt->reset();

            // 3: Citation-only staging record (no text, valid book citation) -> allowed (§4.1.1)
            $stmt->bindValue(':id', 1003, SQLITE3_INTEGER);
            $stmt->bindValue(':book_id', 1, SQLITE3_INTEGER);
            $stmt->bindValue(':no_inbook', '1908', SQLITE3_TEXT);
            $stmt->bindValue(':page_no', '13', SQLITE3_TEXT);
            $stmt->bindValue(':type', 'مقطوع', SQLITE3_TEXT);
            $stmt->bindValue(':grade', 'غير مقيم', SQLITE3_TEXT);
            $stmt->bindValue(':group_id', null, SQLITE3_NULL);
            $stmt->bindValue(':nass', '', SQLITE3_TEXT);
            $stmt->bindValue(':start', null, SQLITE3_NULL);
            $stmt->bindValue(':end', null, SQLITE3_NULL);
            $stmt->execute();
            $stmt->reset();

            // 4: Out-of-bounds offset -> quarantined!
            $stmt->bindValue(':id', 1004, SQLITE3_INTEGER);
            $stmt->bindValue(':book_id', 1, SQLITE3_INTEGER);
            $stmt->bindValue(':no_inbook', '1909', SQLITE3_TEXT);
            $stmt->bindValue(':page_no', '14', SQLITE3_TEXT);
            $stmt->bindValue(':type', 'مرفوع', SQLITE3_TEXT);
            $stmt->bindValue(':grade', 'صحيح', SQLITE3_TEXT);
            $stmt->bindValue(':group_id', null, SQLITE3_NULL);
            $stmt->bindValue(':nass', $full, SQLITE3_TEXT);
            $stmt->bindValue(':start', 5, SQLITE3_INTEGER);
            $stmt->bindValue(':end', 9999, SQLITE3_INTEGER);
            $stmt->execute();
            $stmt->reset();

            // 5: Missing both text AND resolvable citation -> quarantined!
            $stmt->bindValue(':id', 1005, SQLITE3_INTEGER);
            $stmt->bindValue(':book_id', 999, SQLITE3_INTEGER);
            $stmt->bindValue(':no_inbook', '', SQLITE3_TEXT);
            $stmt->bindValue(':page_no', '', SQLITE3_TEXT);
            $stmt->bindValue(':type', 'مقطوع', SQLITE3_TEXT);
            $stmt->bindValue(':grade', '', SQLITE3_TEXT);
            $stmt->bindValue(':group_id', null, SQLITE3_NULL);
            $stmt->bindValue(':nass', '', SQLITE3_TEXT);
            $stmt->bindValue(':start', null, SQLITE3_NULL);
            $stmt->bindValue(':end', null, SQLITE3_NULL);
            $stmt->execute();
        } finally {
            $db->close();
        }

        $reg = app(SourceRegistryService::class)->register(
            sourceKey: 'hadith-kg',
            externalVersion: 'hadiths-v1',
            sha256: (string) hash_file('sha256', $path),
            rawUri: $path,
            manifest: ['offset_convention' => ['detected' => ArabicOffsetValidator::UNIT_CODEPOINTS]],
        );

        $pipeline = app(ImportPipeline::class);
        $pipeline->execute($reg['source_version'], $path, ['step' => 'books']);
        $report = $pipeline->execute($reg['source_version'], $path, ['step' => 'hadiths']);

        $this->assertSame('completed_with_issues', $report['state']);
        $this->assertSame(3, $report['steps']['hadiths']['inserted']);
        $this->assertSame(2, $report['steps']['hadiths']['quarantined']);
        $this->assertSame(2, ImportIssue::query()->where('run_id', $report['run_id'])->count());

        // 3 narrations: 1001 & 1002 have identical text hash yet remain distinct narrations; 1003 is staging_no_text.
        $this->assertSame(3, HadithNarration::query()->count());
        $n1 = HadithNarration::query()->where('source_entry_key', '1001')->firstOrFail();
        $this->assertNull($n1->attributed_person_id); // pos=0 author NEVER written as attributed_person_id

        // Alphanumeric reference "1907a" preserved as string.
        $ref = HadithReference::query()->where('narration_id', $n1->id)->firstOrFail();
        $this->assertSame('1907a', $ref->reference_text);

        // Sliced primary_matn matches expected Arabic matn exactly.
        $primaryMatnLink = NarrationText::query()
            ->with('text')
            ->where('narration_id', $n1->id)
            ->where('role', 'primary_matn')
            ->firstOrFail();
        $this->assertSame($matn, $primaryMatnLink->text?->original_text);
        $this->assertSame(ArabicOffsetValidator::UNIT_CODEPOINTS, $primaryMatnLink->offset_convention);

        // Unchanged re-import produces 0 new outbox events.
        $outboxBefore = OutboxEvent::query()->count();
        $reReport = $pipeline->execute($reg['source_version'], $path, ['step' => 'hadiths']);
        $this->assertSame(3, $reReport['steps']['hadiths']['unchanged']);
        $this->assertSame($outboxBefore, OutboxEvent::query()->count());
    }
}
