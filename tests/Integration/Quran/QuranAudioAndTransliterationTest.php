<?php

declare(strict_types=1);

namespace Tests\Integration\Quran;

use App\Services\Import\Quran\QuranCoreImporter;
use App\Services\Media\MediaAssetService;
use App\Services\Quran\RecitationIntegrityValidator;
use App\Services\ReadModel\ProjectionWorker;
use App\Services\ReadModel\ReadModelStore;
use Database\Seeders\QiraatAndTransliterationSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\Integration\IntegrationTestCase;
use Tests\Integration\UsesCommittedDatabase;

class QuranAudioAndTransliterationTest extends IntegrationTestCase
{
    use UsesCommittedDatabase;

    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();
        Redis::connection('cache')->flushdb();
        Redis::connection('state')->flushdb();

        $this->tempDir = sys_get_temp_dir().'/ehadis-quran-audio-'.bin2hex(random_bytes(4));
        mkdir($this->tempDir, 0777, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tempDir)) {
            foreach (glob($this->tempDir.'/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($this->tempDir);
        }

        parent::tearDown();
    }

    public function test_recitations_media_dedupe_validators_transliterations_and_withdrawal_tombstone(): void
    {
        $jsonPath = $this->createFatihaJson();
        $summary = $this->app->make(QuranCoreImporter::class)->importFromJsonFile($jsonPath, [
            'script' => 'uthmani',
            'riwaya' => 'hafs',
        ]);

        QiraatAndTransliterationSeeder::seedOnConnection('pgsql_direct');

        $conn = DB::connection('pgsql_direct');
        $fatihaId = (int) $conn->table('quran_surahs')->where('number', 1)->value('id');
        $v1TextId = (int) $conn->table('quran_verse_texts')->where('version_id', $summary['text_version_id'])->orderBy('id')->value('id');
        $hafsId = (int) $conn->table('quran_riwayat')->where('code', 'hafs_an_asim')->value('id');
        $warshId = (int) $conn->table('quran_riwayat')->where('code', 'warsh_an_nafi')->value('id');
        $licenseId = (int) $conn->table('licenses')->orderBy('id')->value('id');
        if ($licenseId === 0) {
            $licenseId = (int) $conn->table('licenses')->insertGetId([
                'code' => 'cc-by-4.0',
                'name' => 'CC BY 4.0',
            ]);
        }

        // Reciter is a person in canonical `persons` table (§4.5.4).
        $reciterId = (int) $conn->table('persons')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'canonical_name_ar' => 'محمود خليل الحصري',
            'display_name_fallback' => 'Mahmoud Khalil Al-Husary',
            'is_stub' => false,
            'identity_state' => 'verified',
        ]);

        $validator = $this->app->make(RecitationIntegrityValidator::class);

        // 1. Negative: Warsh riwaya MUST be rejected against Hafs text_version.
        $riwayaRejected = false;
        try {
            $validator->validateRecitationTextCompatibility($warshId, $summary['text_version_id']);
        } catch (InvalidArgumentException) {
            $riwayaRejected = true;
        }
        $this->assertTrue($riwayaRejected);

        // Compatible Hafs passes.
        $validator->validateRecitationTextCompatibility($hafsId, $summary['text_version_id']);

        $recitationId = (int) $conn->table('quran_recitations')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'reciter_id' => $reciterId,
            'riwaya_id' => $hafsId,
            'text_version_id' => $summary['text_version_id'],
            'style_code' => 'murattal',
            'license_id' => $licenseId,
            'review_state' => 'verified',
        ]);

        // 2. SHA-256 storage key deduplication across two independent media_assets rows (§4.5.4).
        $mediaService = $this->app->make(MediaAssetService::class);
        $sampleAudioBytes = "ID3\x03\x00\x00\x00\x00\x00\x00ehadis-test-mp3-frame";

        $asset1Id = $mediaService->registerAsset([
            'bytes' => $sampleAudioBytes,
            'mime_type' => 'audio/mpeg',
            'duration_ms' => 42000,
            'bitrate' => 128,
            'license_id' => $licenseId,
            'rights_state' => 'verified_mirror',
        ]);

        $asset2Id = $mediaService->registerAsset([
            'bytes' => $sampleAudioBytes,
            'mime_type' => 'audio/mpeg',
            'duration_ms' => 42000,
            'bitrate' => 128,
            'license_id' => $licenseId,
            'rights_state' => 'verified_mirror',
        ]);

        $a1 = $conn->table('media_assets')->where('id', $asset1Id)->first(['storage_key', 'sha256']);
        $a2 = $conn->table('media_assets')->where('id', $asset2Id)->first(['storage_key', 'sha256']);
        $this->assertNotNull($a1);
        $this->assertNotNull($a2);
        $this->assertSame((string) $a1->storage_key, (string) $a2->storage_key);
        $this->assertTrue(Storage::disk('shared')->exists((string) $a1->storage_key));

        $surahAudioId = (int) $conn->table('quran_surah_audio')->insertGetId([
            'recitation_id' => $recitationId,
            'surah_id' => $fatihaId,
            'media_asset_id' => $asset1Id,
            'revision' => 1,
            'state' => 'active',
        ]);

        // 3. Second active surah_audio for same (recitation_id, surah_id) rejected by partial UNIQUE.
        $dupActiveRejected = false;
        try {
            $conn->table('quran_surah_audio')->insert([
                'recitation_id' => $recitationId,
                'surah_id' => $fatihaId,
                'media_asset_id' => $asset2Id,
                'revision' => 2,
                'state' => 'active',
            ]);
        } catch (QueryException) {
            $dupActiveRejected = true;
        }
        $this->assertTrue($dupActiveRejected);

        // 4. Timing validation: end_ms > duration_ms rejected by validator; start_ms >= end_ms rejected by DB CHECK.
        $durationExceededRejected = false;
        try {
            $validator->validateAudioTiming($surahAudioId, $v1TextId, 0, 99999);
        } catch (InvalidArgumentException) {
            $durationExceededRejected = true;
        }
        $this->assertTrue($durationExceededRejected);

        $badRangeRejected = false;
        try {
            $conn->table('quran_audio_timings')->insert([
                'surah_audio_id' => $surahAudioId,
                'verse_text_id' => $v1TextId,
                'ordinal' => 0,
                'start_ms' => 5000,
                'end_ms' => 5000,
            ]);
        } catch (QueryException) {
            $badRangeRejected = true;
        }
        $this->assertTrue($badRangeRejected);

        // Valid timing passes and inserts.
        $validator->validateAudioTiming($surahAudioId, $v1TextId, 0, 5200);
        $conn->table('quran_audio_timings')->insert([
            'surah_audio_id' => $surahAudioId,
            'verse_text_id' => $v1TextId,
            'ordinal' => 0,
            'start_ms' => 0,
            'end_ms' => 5200,
        ]);

        // 5. Transliteration stored separately from translation_targets (§4.5.4).
        $schemeId = (int) $conn->table('transliteration_schemes')->where('code', 'tr_latn_diyanet_v1')->value('id');
        $conn->table('quran_transliterations')->insert([
            'verse_text_id' => $v1TextId,
            'scheme_id' => $schemeId,
            'text' => 'Bismillâhirrahmânirrahîm',
            'revision' => 1,
            'review_state' => 'verified',
        ]);
        $this->assertSame(1, $conn->table('quran_transliterations')->count());

        // 6. No-reader auto-warm -> Redis HIT for audio manifest (0 audio bytes inside Redis!).
        $worker = $this->app->make(ProjectionWorker::class);
        for ($i = 0; $i < 20; $i++) {
            if ($worker->runOnce(100) === 0) {
                break;
            }
        }

        $store = $this->app->make(ReadModelStore::class);
        $manifestRead = $store->atomicReadFull('quran_audio', $surahAudioId, 'global', 'manifest');
        $this->assertSame('HIT', $manifestRead->status);
        /** @var array<string, mixed> $manifest */
        $manifest = json_decode((string) $manifestRead->body, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('verified_mirror', $manifest['media']['rights_state']);
        $this->assertCount(1, $manifest['timings']);

        // 7. Rights withdrawal -> tombstone in Redis without manual cache clear.
        $conn->table('media_assets')->where('id', $asset1Id)->update(['rights_state' => 'withdrawn']);
        for ($i = 0; $i < 10; $i++) {
            if ($worker->runOnce(100) === 0) {
                break;
            }
        }

        $afterWithdraw = $store->atomicReadFull('quran_audio', $surahAudioId, 'global', 'manifest');
        $this->assertSame('TOMBSTONE', $afterWithdraw->status);
    }

    private function createFatihaJson(): string
    {
        $path = $this->tempDir.'/fatiha.json';
        $data = [
            'surahs' => [
                [
                    'number' => 1,
                    'canonical_verse_count' => 1,
                    'revelation_type' => 'meccan',
                    'name_ar' => 'الفاتحة',
                    'verses' => [
                        ['number' => 1, 'exact_text' => 'بِسْمِ اللَّهِ الرَّحْمَٰنِ الرَّحِيمِ'],
                    ],
                ],
            ],
        ];
        file_put_contents($path, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        return $path;
    }
}
