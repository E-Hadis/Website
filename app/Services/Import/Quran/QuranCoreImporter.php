<?php

declare(strict_types=1);

namespace App\Services\Import\Quran;

use App\Services\Import\SourceRegistryService;
use App\Services\Quran\ArabicTextNormalizer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final class QuranCoreImporter
{
    public function __construct(
        private readonly ArabicTextNormalizer $normalizer = new ArabicTextNormalizer,
        private readonly ?SourceRegistryService $registry = null,
    ) {}

    /**
     * Import verified Arabic Qur'an core data (surahs, verses, verbatim exact_text + checksum) idempotently.
     *
     * @param  array{
     *     source_key?: string,
     *     external_version?: string,
     *     license_code?: string,
     *     attribution_text?: string,
     *     scheme_code?: string,
     *     scheme_label?: string,
     *     script?: string,
     *     riwaya?: string,
     *     expected_sha256?: ?string
     * }  $options
     * @return array{surahs: int, verses: int, verse_texts: int, text_version_id: int, file_sha256: string}
     */
    public function importFromJsonFile(string $filePath, array $options = []): array
    {
        if (! is_file($filePath) || ! is_readable($filePath)) {
            throw new RuntimeException("Qur'an source file not readable: [{$filePath}].");
        }

        $actualSha = hash_file('sha256', $filePath);
        if (! is_string($actualSha)) {
            throw new RuntimeException("Failed to compute SHA-256 for [{$filePath}].");
        }

        $expectedSha = $options['expected_sha256'] ?? null;
        if (is_string($expectedSha) && $expectedSha !== '' && ! hash_equals(strtolower($expectedSha), strtolower($actualSha))) {
            throw new RuntimeException("Qur'an source checksum mismatch: expected [{$expectedSha}], got [{$actualSha}].");
        }

        $raw = file_get_contents($filePath);
        if ($raw === false) {
            throw new RuntimeException("Failed reading [{$filePath}].");
        }

        /** @var mixed $decoded */
        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($decoded) || ! isset($decoded['surahs']) || ! is_array($decoded['surahs'])) {
            throw new RuntimeException("Invalid Qur'an JSON format: missing 'surahs' array.");
        }

        $sourceKey = $options['source_key'] ?? 'tanzil-quran';
        $externalVersion = $options['external_version'] ?? 'v1.1';
        $schemeCode = $options['scheme_code'] ?? 'hafs_kufi_canonical';
        $schemeLabel = $options['scheme_label'] ?? 'Hafs an Asim (Kufi Canonical)';
        $script = $options['script'] ?? 'uthmani';
        $riwaya = $options['riwaya'] ?? 'hafs';

        $registry = $this->registry ?? app(SourceRegistryService::class);
        $reg = $registry->register(
            sourceKey: $sourceKey,
            externalVersion: $externalVersion,
            sha256: $actualSha,
            rawUri: $filePath,
            manifest: ['script' => $script, 'riwaya' => $riwaya, 'scheme' => $schemeCode],
        );
        $sourceVersionId = (int) $reg['source_version']->id;

        $conn = DB::connection('pgsql_direct');

        return $conn->transaction(function () use ($conn, $decoded, $sourceVersionId, $schemeCode, $schemeLabel, $script, $riwaya, $actualSha, $options): array {
            $arLocaleId = (int) $conn->table('locales')->where('code', 'ar')->value('id');
            if ($arLocaleId === 0) {
                $arLocaleId = (int) $conn->table('locales')->insertGetId([
                    'code' => 'ar',
                    'name' => 'Arabic',
                    'direction' => 'rtl',
                    'enabled' => true,
                ]);
            }

            $schemeId = (int) $conn->table('quran_numbering_schemes')->where('code', $schemeCode)->value('id');
            if ($schemeId === 0) {
                $schemeId = (int) $conn->table('quran_numbering_schemes')->insertGetId([
                    'code' => $schemeCode,
                    'label' => $schemeLabel,
                ]);
            }

            $textVersionId = (int) $conn->table('quran_text_versions')
                ->where('source_version_id', $sourceVersionId)
                ->where('numbering_scheme_id', $schemeId)
                ->where('script', $script)
                ->where('riwaya', $riwaya)
                ->value('id');

            if ($textVersionId === 0) {
                $textVersionId = (int) $conn->table('quran_text_versions')->insertGetId([
                    'source_version_id' => $sourceVersionId,
                    'numbering_scheme_id' => $schemeId,
                    'script' => $script,
                    'riwaya' => $riwaya,
                    'checksum' => $actualSha,
                    'review_state' => 'verified',
                ]);
            }

            // Record attribution (e.g. Tanzil CC BY 3.0 verbatim) if provided.
            $attributionText = $options['attribution_text'] ?? 'Tanzil Qur\'an Text (CC BY 3.0, verbatim)';
            $sourceRow = $conn->table('source_versions as sv')
                ->join('data_sources as ds', 'ds.id', '=', 'sv.source_id')
                ->where('sv.id', $sourceVersionId)
                ->first(['ds.id as data_source_id', 'ds.license_id', 'ds.trust_status']);

            if ($sourceRow !== null && $sourceRow->license_id !== null) {
                $attrExists = $conn->table('attribution_records')
                    ->where('data_source_id', (int) $sourceRow->data_source_id)
                    ->where('target_type', 'quran_text_version')
                    ->where('target_id', $textVersionId)
                    ->exists();
                if (! $attrExists) {
                    $rightsState = (string) $sourceRow->trust_status === 'approved' ? 'verified' : 'pending';
                    $conn->table('attribution_records')->insert([
                        'data_source_id' => (int) $sourceRow->data_source_id,
                        'source_version_id' => $sourceVersionId,
                        'license_id' => (int) $sourceRow->license_id,
                        'target_type' => 'quran_text_version',
                        'target_id' => $textVersionId,
                        'attribution_text' => $attributionText,
                        'rights_state' => $rightsState,
                    ]);
                }
            }

            $surahCount = 0;
            $verseCount = 0;
            $verseTextCount = 0;

            foreach ($decoded['surahs'] as $surahData) {
                if (! is_array($surahData)) {
                    continue;
                }
                $number = (int) ($surahData['number'] ?? 0);
                /** @var list<array<string, mixed>> $verses */
                $verses = is_array($surahData['verses'] ?? null) ? $surahData['verses'] : [];
                $declaredCount = isset($surahData['canonical_verse_count'])
                    ? (int) $surahData['canonical_verse_count']
                    : count($verses);

                if ($verses !== [] && count($verses) !== $declaredCount) {
                    throw new RuntimeException("Surah #{$number} canonical_verse_count mismatch: declared {$declaredCount}, actual ".count($verses).'.');
                }

                $surahId = (int) $conn->table('quran_surahs')->where('number', $number)->value('id');
                if ($surahId === 0) {
                    $surahId = (int) $conn->table('quran_surahs')->insertGetId([
                        'public_id' => (string) Str::uuid(),
                        'number' => $number,
                        'canonical_verse_count' => $declaredCount,
                        'revelation_type' => isset($surahData['revelation_type']) && is_string($surahData['revelation_type'])
                            ? $surahData['revelation_type']
                            : null,
                        'metadata' => isset($surahData['metadata']) && is_array($surahData['metadata'])
                            ? json_encode($surahData['metadata'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
                            : null,
                    ]);
                }
                $surahCount++;

                if (isset($surahData['name_ar']) && is_string($surahData['name_ar']) && trim($surahData['name_ar']) !== '') {
                    $conn->insert(
                        "INSERT INTO quran_surah_names (surah_id, locale_id, name, name_kind) VALUES (?, ?, ?, 'primary') ON CONFLICT (surah_id, locale_id) WHERE name_kind = 'primary' DO NOTHING",
                        [$surahId, $arLocaleId, trim($surahData['name_ar'])]
                    );
                }

                foreach ($verses as $vData) {
                    $vNum = (int) ($vData['number'] ?? 0);
                    $exactText = (string) ($vData['exact_text'] ?? '');
                    if ($vNum <= 0 || $exactText === '') {
                        throw new RuntimeException("Invalid verse entry in surah #{$number}.");
                    }

                    $verseId = (int) $conn->table('quran_verses')
                        ->where('surah_id', $surahId)
                        ->where('verse_number', $vNum)
                        ->value('id');

                    if ($verseId === 0) {
                        $verseId = (int) $conn->table('quran_verses')->insertGetId([
                            'public_id' => (string) Str::uuid(),
                            'surah_id' => $surahId,
                            'verse_number' => $vNum,
                        ]);
                    }
                    $verseCount++;

                    $verseChecksum = $this->normalizer->checksum($exactText);
                    if (isset($vData['checksum']) && is_string($vData['checksum']) && ! hash_equals(strtolower($vData['checksum']), $verseChecksum)) {
                        throw new RuntimeException("Verse {$number}:{$vNum} exact_text checksum mismatch.");
                    }

                    $normalizedSearch = $this->normalizer->normalizeForSearch($exactText);
                    $textExists = $conn->table('quran_verse_texts')
                        ->where('verse_id', $verseId)
                        ->where('version_id', $textVersionId)
                        ->exists();

                    if (! $textExists) {
                        $conn->table('quran_verse_texts')->insert([
                            'verse_id' => $verseId,
                            'version_id' => $textVersionId,
                            'exact_text' => $exactText,
                            'normalized_search_text' => $normalizedSearch,
                            'checksum' => $verseChecksum,
                        ]);
                        $verseTextCount++;
                    }
                }
            }

            return [
                'surahs' => $surahCount,
                'verses' => $verseCount,
                'verse_texts' => $verseTextCount,
                'text_version_id' => $textVersionId,
                'file_sha256' => $actualSha,
            ];
        });
    }
}
