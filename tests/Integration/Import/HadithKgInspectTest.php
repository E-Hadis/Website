<?php

declare(strict_types=1);

namespace Tests\Integration\Import;

use App\Models\DataSource;
use App\Models\SourceVersion;
use App\Services\Import\SqliteInspector;
use SQLite3;
use Tests\Integration\IntegrationTestCase;
use Tests\Integration\UsesCommittedDatabase;

class HadithKgInspectTest extends IntegrationTestCase
{
    use UsesCommittedDatabase;

    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempDir = sys_get_temp_dir().'/ehadis-inspect-'.bin2hex(random_bytes(4));
        if (! is_dir($this->tempDir)) {
            mkdir($this->tempDir, 0775, true);
        }
    }

    protected function tearDown(): void
    {
        $this->cleanupTempDir($this->tempDir);
        parent::tearDown();
    }

    public function test_inspect_command_reads_mini_fixture_verifies_offset_and_pos0_and_registers_idempotently(): void
    {
        $dbPath = $this->createMiniHadithKgFixture('hadith_kg_mini.sqlite');
        $manifestPath = $this->tempDir.'/manifest.json';
        $expectedSha = (string) hash_file('sha256', $dbPath);

        $this->artisan('ehadis:import:inspect', [
            'path' => $dbPath,
            '--source-key' => 'hadith-kg',
            '--external-version' => 'mini-v1',
            '--expected-sha256' => $expectedSha,
            '--output' => $manifestPath,
            '--register-source' => true,
        ])->assertExitCode(0);

        $this->assertFileExists($manifestPath);

        /** @var array<string, mixed> $manifest */
        $manifest = json_decode((string) file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame($expectedSha, $manifest['sha256']);
        $this->assertSame(6, $manifest['table_count']);
        $this->assertSame('1', $manifest['meta']['count_books'] ?? null);
        $this->assertTrue((bool) ($manifest['pos_zero_semantics']['verified'] ?? false));
        $this->assertSame('unicode_codepoints', $manifest['offset_convention']['detected'] ?? null);
        $this->assertLessThanOrEqual(128.0, (float) $manifest['memory_peak_mb']);

        $source = DataSource::query()->where('key', 'hadith-kg')->firstOrFail();
        $this->assertSame(1, SourceVersion::query()->where('source_id', $source->id)->where('sha256', $expectedSha)->count());

        // Second run with same (source_id, sha256) must be idempotent and NOT create a duplicate row.
        $this->artisan('ehadis:import:inspect', [
            'path' => $dbPath,
            '--source-key' => 'hadith-kg',
            '--external-version' => 'mini-v1',
            '--expected-sha256' => $expectedSha,
            '--output' => 'none',
            '--register-source' => true,
        ])->assertExitCode(0);

        $this->assertSame(1, SourceVersion::query()->where('source_id', $source->id)->where('sha256', $expectedSha)->count());
    }

    public function test_checksum_mismatch_aborts_without_writing_manifest_or_source_version(): void
    {
        $dbPath = $this->createMiniHadithKgFixture('checksum_fail.sqlite');
        $manifestPath = $this->tempDir.'/should_not_exist.json';

        $this->artisan('ehadis:import:inspect', [
            'path' => $dbPath,
            '--expected-sha256' => str_repeat('0', 64),
            '--output' => $manifestPath,
            '--register-source' => true,
        ])->assertExitCode(1);

        $this->assertFileDoesNotExist($manifestPath);
        $this->assertSame(0, SourceVersion::query()->count());
    }

    public function test_read_only_file_permission_succeeds_and_corrupt_header_fails(): void
    {
        $dbPath = $this->createMiniHadithKgFixture('readonly.sqlite');
        chmod($dbPath, 0444);

        try {
            $inspector = app(SqliteInspector::class);
            $manifest = $inspector->inspect($dbPath);

            $this->assertSame(6, $manifest['table_count']);
            $this->assertSame('unicode_codepoints', $manifest['offset_convention']['detected']);
        } finally {
            @chmod($dbPath, 0644);
        }

        $corruptPath = $this->tempDir.'/corrupt.db';
        file_put_contents($corruptPath, 'NOT A VALID SQLITE DATABASE HEADER');

        $this->artisan('ehadis:import:inspect', [
            'path' => $corruptPath,
            '--output' => 'none',
        ])->assertExitCode(1);
    }

    public function test_path_traversal_is_rejected(): void
    {
        $this->artisan('ehadis:import:inspect', [
            'path' => '../secret.db',
            '--output' => 'none',
        ])->assertExitCode(1);
    }

    private function createMiniHadithKgFixture(string $filename): string
    {
        $path = $this->tempDir.'/'.$filename;
        $db = new SQLite3($path, SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE);

        try {
            $db->exec('CREATE TABLE meta (key TEXT PRIMARY KEY, value TEXT NOT NULL)');
            $db->exec('CREATE TABLE books (id INTEGER PRIMARY KEY, name TEXT NOT NULL, author_no INTEGER NOT NULL, author_name TEXT NOT NULL, hadith_qty INTEGER NOT NULL)');
            $db->exec('CREATE TABLE rawis (id INTEGER PRIMARY KEY, name TEXT NOT NULL, nickname TEXT NOT NULL, rank_no INTEGER NOT NULL, rank TEXT)');
            $db->exec('CREATE TABLE hadiths (id INTEGER PRIMARY KEY, book_id INTEGER NOT NULL, no_inbook INTEGER NOT NULL, page_no INTEGER NOT NULL, type_no INTEGER NOT NULL, type TEXT NOT NULL, matn_no INTEGER NOT NULL, matn TEXT NOT NULL, nass TEXT NOT NULL, matn_start INTEGER, matn_end INTEGER)');
            $db->exec('CREATE TABLE sanads (id INTEGER PRIMARY KEY, hadith_id INTEGER NOT NULL, matn_no INTEGER NOT NULL, matn TEXT NOT NULL, hukum TEXT NOT NULL, length INTEGER)');
            $db->exec('CREATE TABLE sanad_rawis (sanad_id INTEGER NOT NULL, pos INTEGER NOT NULL, rawi_id INTEGER NOT NULL, PRIMARY KEY (sanad_id, pos)) WITHOUT ROWID');

            $db->exec("INSERT INTO meta (key, value) VALUES ('count_books', '1'), ('count_hadiths', '1')");
            $db->exec("INSERT INTO books (id, name, author_no, author_name, hadith_qty) VALUES (1, 'صحيح البخاري', 100, 'محمد بن إسماعيل البخاري', 1)");
            $db->exec("INSERT INTO rawis (id, name, nickname, rank_no, rank) VALUES (100, 'محمد بن إسماعيل البخاري', 'البخاري', 1, 'إمام'), (200, 'عمر بن الخطاب', 'أبو حفص', 1, 'صحابي')");

            // Diacritized Arabic text where UTF-8 byte offsets differ significantly from Unicode codepoint offsets.
            $prefix = 'حَدَّثَنَا الحُمَيْدِيُّ قَالَ: ';
            $matn = 'إِنَّمَا الأَعْمَالُ بِالنِّيَّاتِ وَإِنَّمَا لِكُلِّ امْرِئٍ مَا نَوَى';
            $full = $prefix.$matn;
            $matnStart = mb_strlen($prefix, 'UTF-8');
            $matnEnd = mb_strlen($full, 'UTF-8');

            $stmt = $db->prepare('INSERT INTO hadiths (id, book_id, no_inbook, page_no, type_no, type, matn_no, matn, nass, matn_start, matn_end) VALUES (1, 1, 1, 1, 1, :type, 0, :matn, :nass, :start, :end)');
            assert($stmt !== false);
            $stmt->bindValue(':type', 'مرفوع', SQLITE3_TEXT);
            $stmt->bindValue(':matn', 'صحيح', SQLITE3_TEXT);
            $stmt->bindValue(':nass', $full, SQLITE3_TEXT);
            $stmt->bindValue(':start', $matnStart, SQLITE3_INTEGER);
            $stmt->bindValue(':end', $matnEnd, SQLITE3_INTEGER);
            $stmt->execute();

            $db->exec("INSERT INTO sanads (id, hadith_id, matn_no, matn, hukum, length) VALUES (10, 1, 0, 'صحيح', 'إسناده صحيح', 2)");
            $db->exec('INSERT INTO sanad_rawis (sanad_id, pos, rawi_id) VALUES (10, 0, 100), (10, 1, 200)');
        } finally {
            $db->close();
        }

        return $path;
    }

    private function cleanupTempDir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $full = $dir.'/'.$entry;
            @chmod($full, 0644);
            if (is_file($full)) {
                @unlink($full);
            }
        }

        @rmdir($dir);
    }
}
