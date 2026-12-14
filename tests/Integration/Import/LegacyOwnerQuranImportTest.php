<?php

declare(strict_types=1);

namespace Tests\Integration\Import;

use App\Services\Import\Legacy\LegacyOwnerQuranImporter;
use App\Services\ReadModel\ProjectionWorker;
use App\Services\ReadModel\ReadModelStore;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Tests\Integration\IntegrationTestCase;
use Tests\Integration\UsesCommittedDatabase;

class LegacyOwnerQuranImportTest extends IntegrationTestCase
{
    use UsesCommittedDatabase;

    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();
        Redis::connection('cache')->flushdb();
        Redis::connection('state')->flushdb();

        $this->tempDir = sys_get_temp_dir().'/ehadis-legacy-import-'.bin2hex(random_bytes(4));
        mkdir($this->tempDir, 0777, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tempDir)) {
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->tempDir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($it as $file) {
                if ($file->isDir()) {
                    @rmdir($file->getPathname());
                } else {
                    @unlink($file->getPathname());
                }
            }
            @rmdir($this->tempDir);
        }

        parent::tearDown();
    }

    public function test_7_verses_across_ar_tr_latin_merge_into_7_canonical_verses_with_idempotency_and_rights_gate(): void
    {
        $this->createLegacyFixture();
        $importer = $this->app->make(LegacyOwnerQuranImporter::class);

        // 1. Restricted rights_state does NOT publish Turkish meals publicly.
        $restricted = $importer->importFromDirectory($this->tempDir.'/data', [
            'rights_state' => 'restricted',
            'audio_dir' => $this->tempDir.'/audio',
        ]);
        $this->assertSame(1, $restricted['surahs']);
        $this->assertSame(7, $restricted['verses']);
        $this->assertSame(7, $restricted['ar_texts']);
        $this->assertSame(0, $restricted['tr_translations']);
        $this->assertSame(7, $restricted['transliterations']);
        $this->assertSame(2, $restricted['audio_assets']);

        $conn = DB::connection('pgsql_direct');
        $this->assertSame(0, $conn->table('translation_publications')->count());

        // 2. Verified rights_state publishes Turkish meals while keeping canonical quran_verses = 7 (NOT 21!).
        $verified = $importer->importFromDirectory($this->tempDir.'/data', [
            'rights_state' => 'verified',
        ]);
        $this->assertSame(0, $verified['verses']);
        $this->assertSame(7, $verified['tr_translations']);

        $this->assertSame(7, $conn->table('quran_verses')->count());
        $this->assertSame(7, $conn->table('quran_verse_texts')->count());
        $this->assertSame(7, $conn->table('translation_targets')->count());
        $this->assertSame(7, $conn->table('quran_transliterations')->count());
        $this->assertSame(21, $conn->table('import_mappings')->where('source_table', 'verses')->where('target_type', 'quran_verse')->count());

        // 3. Re-import is idempotent with ZERO spurious outbox events.
        $outboxBefore = $conn->table('outbox_events')->count();
        $reimport = $importer->importFromDirectory($this->tempDir.'/data', ['rights_state' => 'verified']);
        $this->assertSame(0, $reimport['tr_translations']);
        $this->assertSame(0, $reimport['transliterations']);
        $this->assertSame($outboxBefore, $conn->table('outbox_events')->count());

        // 4. No-reader auto-warm warms Arabic surah and Turkish meal independently.
        $worker = $this->app->make(ProjectionWorker::class);
        for ($i = 0; $i < 25; $i++) {
            if ($worker->runOnce(100) === 0) {
                break;
            }
        }

        $surahId = (int) $conn->table('quran_surahs')->where('number', 1)->value('id');
        $editionId = (int) $conn->table('translation_editions')->where('code', 'legacy-tr-book-1')->value('id');
        $store = $this->app->make(ReadModelStore::class);

        $arRead = $store->atomicReadFull('quran_surah', $surahId, 'global', 'detail');
        $trRead = $store->atomicReadFull('quran_meal', $surahId, 'ed'.$editionId, 'surah_edition');
        $this->assertSame('HIT', $arRead->status);
        $this->assertSame('HIT', $trRead->status);
    }

    private function createLegacyFixture(): void
    {
        mkdir($this->tempDir.'/data', 0777, true);
        mkdir($this->tempDir.'/audio/ar', 0777, true);
        mkdir($this->tempDir.'/audio/tr', 0777, true);

        file_put_contents($this->tempDir.'/audio/ar/001.mp3', 'fake-ar-mp3-001');
        file_put_contents($this->tempDir.'/audio/tr/001.mp3', 'fake-tr-mp3-001');

        file_put_contents($this->tempDir.'/data/surah.json', json_encode([
            ['id' => 1, 'little' => 1, 'slug' => 'fatiha', 'descent_order' => 5],
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        file_put_contents($this->tempDir.'/data/surah_names.json', json_encode([
            ['surah_id' => 1, 'language_id' => 1, 'name' => 'Fâtiha'],
            ['surah_id' => 1, 'language_id' => 2, 'name' => 'الفاتحة'],
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        file_put_contents($this->tempDir.'/data/books.json', json_encode([
            ['id' => 1, 'name' => 'Diyanet İşleri Başkanlığı Meali'],
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        $verses = [];
        $pk = 1;
        for ($v = 1; $v <= 7; $v++) {
            $verses[] = ['id' => $pk++, 'surah_id' => 1, 'verse_id' => $v, 'language_id' => 2, 'book_id' => null, 'text' => 'آية عربية رقم '.$v];
            $verses[] = ['id' => $pk++, 'surah_id' => 1, 'verse_id' => $v, 'language_id' => 1, 'book_id' => 1, 'text' => 'Türkçe meal ayet '.$v];
            $verses[] = ['id' => $pk++, 'surah_id' => 1, 'verse_id' => $v, 'language_id' => 4, 'book_id' => null, 'text' => 'Latin okunus ayet '.$v];
        }
        file_put_contents($this->tempDir.'/data/verses.json', json_encode($verses, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }
}
