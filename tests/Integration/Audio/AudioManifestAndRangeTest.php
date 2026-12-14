<?php

declare(strict_types=1);

namespace Tests\Integration\Audio;

use App\Services\Import\Quran\QuranCoreImporter;
use App\Services\Media\MediaAssetService;
use App\Services\ReadModel\ProjectionWorker;
use App\Services\ReadModel\ReadModelStore;
use Database\Seeders\QiraatAndTransliterationSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Integration\IntegrationTestCase;
use Tests\Integration\UsesCommittedDatabase;

class AudioManifestAndRangeTest extends IntegrationTestCase
{
    use UsesCommittedDatabase;

    private string $tempDir;

    private string $mediaRelativePath = 'media/sample-range.mp3';

    protected function setUp(): void
    {
        parent::setUp();
        Redis::connection('cache')->flushdb();
        Redis::connection('state')->flushdb();

        $this->tempDir = sys_get_temp_dir().'/ehadis-p4-audio-'.bin2hex(random_bytes(4));
        mkdir($this->tempDir, 0777, true);

        // Write 8 KB MP3 header + payload to shared storage disk served statically by Caddy (zero PHP proxy).
        Storage::disk('shared')->put($this->mediaRelativePath, "ID3\x03\x00\x00\x00\x00\x00\x00".str_repeat('A', 8182));
    }

    protected function tearDown(): void
    {
        Storage::disk('shared')->delete($this->mediaRelativePath);
        if (is_dir($this->tempDir)) {
            foreach (glob($this->tempDir.'/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($this->tempDir);
        }

        parent::tearDown();
    }

    public function test_static_caddy_range_206_without_php_proxy_and_zero_sql_audio_manifest(): void
    {
        // 1. Real FrankenPHP/Caddy static Range 206 test (no PHP audio proxy — §4.5.4 / TASK-0405).
        $resp = Http::withHeaders(['Range' => 'bytes=0-1023'])
            ->get('http://127.0.0.1:8000/media/sample-range.mp3');

        $this->assertSame(206, $resp->status());
        $this->assertSame('bytes 0-1023/8192', $resp->header('Content-Range'));
        $this->assertSame('bytes', $resp->header('Accept-Ranges'));
        $this->assertStringContainsString('audio/mpeg', strtolower($resp->header('Content-Type')));
        $this->assertNotSame('', $resp->header('ETag'));
        $this->assertSame(1024, strlen($resp->body()));

        // 2. Warm audio manifest from Redis executes ZERO SQL and ZERO upstream HTTP calls.
        $quranPath = $this->tempDir.'/fatiha.json';
        file_put_contents($quranPath, json_encode([
            'surahs' => [[
                'number' => 1,
                'canonical_verse_count' => 1,
                'revelation_type' => 'meccan',
                'name_ar' => 'الفاتحة',
                'verses' => [['number' => 1, 'exact_text' => 'بِسْمِ اللَّهِ الرَّحْمَٰنِ الرَّحِيمِ']],
            ]],
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        $core = $this->app->make(QuranCoreImporter::class)->importFromJsonFile($quranPath);
        QiraatAndTransliterationSeeder::seedOnConnection('pgsql_direct');

        $conn = DB::connection('pgsql_direct');
        $surahId = (int) $conn->table('quran_surahs')->where('number', 1)->value('id');
        $hafsId = (int) $conn->table('quran_riwayat')->where('code', 'hafs_an_asim')->value('id');
        $licenseId = (int) $conn->table('licenses')->orderBy('id')->value('id');
        if ($licenseId === 0) {
            $licenseId = (int) $conn->table('licenses')->insertGetId(['code' => 'cc-by-4.0', 'name' => 'CC BY 4.0']);
        }
        $reciterId = (int) $conn->table('persons')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'canonical_name_ar' => 'الحصري',
            'display_name_fallback' => 'Al-Husary',
            'is_stub' => false,
            'identity_state' => 'verified',
        ]);
        $recitationId = (int) $conn->table('quran_recitations')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'reciter_id' => $reciterId,
            'riwaya_id' => $hafsId,
            'text_version_id' => $core['text_version_id'],
            'style_code' => 'murattal',
            'license_id' => $licenseId,
            'review_state' => 'verified',
        ]);
        $assetId = $this->app->make(MediaAssetService::class)->registerAsset([
            'bytes' => (string) Storage::disk('shared')->get($this->mediaRelativePath),
            'mime_type' => 'audio/mpeg',
            'duration_ms' => 15000,
            'license_id' => $licenseId,
            'rights_state' => 'verified_mirror',
        ]);
        $surahAudioId = (int) $conn->table('quran_surah_audio')->insertGetId([
            'recitation_id' => $recitationId,
            'surah_id' => $surahId,
            'media_asset_id' => $assetId,
            'revision' => 1,
            'state' => 'active',
        ]);

        $worker = $this->app->make(ProjectionWorker::class);
        for ($i = 0; $i < 20; $i++) {
            if ($worker->runOnce(100) === 0) {
                break;
            }
        }

        $store = $this->app->make(ReadModelStore::class);
        DB::connection('pgsql')->flushQueryLog();
        DB::connection('pgsql')->enableQueryLog();
        $read = $store->atomicReadFull('quran_audio', $surahAudioId, 'global', 'manifest');
        $sqlCount = count(DB::connection('pgsql')->getQueryLog());
        DB::connection('pgsql')->disableQueryLog();

        $this->assertSame(0, $sqlCount);
        $this->assertSame('HIT', $read->status);
    }
}
