<?php

declare(strict_types=1);

namespace App\Services\Import\Legacy;

use App\Services\Import\SourceRegistryService;
use App\Services\Quran\ArabicTextNormalizer;
use App\Services\Translation\TranslationService;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final class LegacyOwnerQuranImporter
{
    public function __construct(
        private readonly ArabicTextNormalizer $normalizer = new ArabicTextNormalizer,
        private readonly TranslationService $translations = new TranslationService,
        private readonly ?SourceRegistryService $registry = null,
    ) {}

    /**
     * Import owner/legacy Qur'an dataset (ar/tr/Latin + optional audio metadata) into canonical tables (§4.7, §4.7.1).
     * Never duplicates canonical quran_verses across languages, never routes Latin reading into translation_targets,
     * and never overwrites verified texts with AI.
     *
     * @param  array{
     *     rights_state?: string,
     *     audio_dir?: ?string,
     *     limit_surahs?: ?int
     * }  $options
     * @return array{surahs: int, verses: int, ar_texts: int, tr_translations: int, transliterations: int, mappings: int, audio_assets: int}
     */
    public function importFromDirectory(string $dataDir, array $options = []): array
    {
        if (! is_dir($dataDir)) {
            throw new RuntimeException("Legacy data directory not found: [{$dataDir}].");
        }

        $surahFile = $dataDir.'/surah.json';
        $versesFile = $dataDir.'/verses.json';
        if (! is_file($surahFile) || ! is_file($versesFile)) {
            throw new RuntimeException("Required legacy files (surah.json, verses.json) missing in [{$dataDir}].");
        }

        $rightsState = (string) ($options['rights_state'] ?? 'restricted');
        $limitSurahs = isset($options['limit_surahs']) && $options['limit_surahs'] > 0
            ? $options['limit_surahs']
            : null;

        /** @var list<array<string, mixed>> $surahsRaw */
        $surahsRaw = $this->readJsonArray($surahFile);
        /** @var list<array<string, mixed>> $surahNamesRaw */
        $surahNamesRaw = is_file($dataDir.'/surah_names.json') ? $this->readJsonArray($dataDir.'/surah_names.json') : [];
        /** @var list<array<string, mixed>> $booksRaw */
        $booksRaw = is_file($dataDir.'/books.json') ? $this->readJsonArray($dataDir.'/books.json') : [];
        /** @var list<array<string, mixed>> $versesRaw */
        $versesRaw = $this->readJsonArray($versesFile);

        $registry = $this->registry ?? app(SourceRegistryService::class);
        $reg = $registry->register(
            sourceKey: 'owner-legacy-quran',
            externalVersion: 'legacy-v1',
            sha256: hash_file('sha256', $versesFile) ?: str_repeat('a', 64),
            rawUri: $dataDir,
            manifest: ['rights_state' => $rightsState],
        );
        $sourceVersion = $reg['source_version'];
        $sourceId = (int) $sourceVersion->source_id;
        $sourceVersionId = (int) $sourceVersion->id;

        $conn = DB::connection('pgsql_direct');
        $conn->statement('SET synchronous_commit = off');

        return (function () use (
            $conn,
            $sourceId,
            $sourceVersionId,
            $surahsRaw,
            $surahNamesRaw,
            $booksRaw,
            $versesRaw,
            $rightsState,
            $limitSurahs,
            $options
        ): array {
            $arLocaleId = $this->ensureLocale($conn, 'ar', 'Arabic', 'rtl');
            $trLocaleId = $this->ensureLocale($conn, 'tr', 'Turkish', 'ltr');
            $enLocaleId = $this->ensureLocale($conn, 'en', 'English', 'ltr');

            $licenseId = (int) $conn->table('licenses')->orderBy('id')->value('id');
            if ($licenseId === 0) {
                $licenseId = (int) $conn->table('licenses')->insertGetId([
                    'code' => 'owner-rights',
                    'name' => 'Owner / Licensed Rights',
                ]);
            }

            $schemeId = (int) $conn->table('quran_numbering_schemes')->where('code', 'hafs_kufi_canonical')->value('id');
            if ($schemeId === 0) {
                $schemeId = (int) $conn->table('quran_numbering_schemes')->insertGetId([
                    'code' => 'hafs_kufi_canonical',
                    'label' => 'Hafs an Asim (Kufi Canonical)',
                ]);
            }

            $textVersionId = (int) $conn->table('quran_text_versions')
                ->where('source_version_id', $sourceVersionId)
                ->where('numbering_scheme_id', $schemeId)
                ->where('script', 'uthmani')
                ->where('riwaya', 'hafs')
                ->value('id');
            if ($textVersionId === 0) {
                $textVersionId = (int) $conn->table('quran_text_versions')->insertGetId([
                    'source_version_id' => $sourceVersionId,
                    'numbering_scheme_id' => $schemeId,
                    'script' => 'uthmani',
                    'riwaya' => 'hafs',
                    'checksum' => hash('sha256', 'owner-legacy-ar-v1'),
                    'review_state' => 'verified',
                ]);
            }

            $trLatnSchemeId = $this->ensureTransliterationScheme($conn, 'tr_latn_owner_v1', $trLocaleId, 'Turkish Latin phonetic reading');
            $enLatnSchemeId = $this->ensureTransliterationScheme($conn, 'en_latn_buckwalter_v1', $enLocaleId, 'English/Buckwalter phonetic reading');

            // 1. Register Turkish translation editions from books.json (respecting rights_state gate).
            $editionState = $rightsState === 'verified' ? 'published' : 'draft';
            /** @var array<int, int> $legacyBookToEditionId */
            $legacyBookToEditionId = [];
            foreach ($booksRaw as $book) {
                $bid = (int) ($book['id'] ?? 0);
                if ($bid <= 0) {
                    continue;
                }
                $code = 'legacy-tr-book-'.$bid;
                $edId = (int) $conn->table('translation_editions')->where('code', $code)->value('id');
                if ($edId === 0) {
                    $title = is_string($book['name'] ?? null) ? trim($book['name']) : 'Legacy Turkish Meal #'.$bid;
                    $edId = (int) $conn->table('translation_editions')->insertGetId([
                        'public_id' => (string) Str::uuid(),
                        'locale_id' => $trLocaleId,
                        'code' => $code,
                        'kind' => 'import',
                        'title' => $title,
                        'license_id' => $licenseId,
                        'state' => $editionState,
                    ]);
                }
                $legacyBookToEditionId[$bid] = $edId;
            }

            // Group verses by (surah_num, verse_num) to compute exact canonical_verse_count per surah.
            /** @var array<int, array<int, list<array<string, mixed>>>> $grouped */
            $grouped = [];
            foreach ($versesRaw as $vr) {
                $sNum = (int) ($vr['surah_id'] ?? 0);
                $vNum = (int) ($vr['verse_id'] ?? 0);
                if ($sNum <= 0 || $vNum <= 0) {
                    continue;
                }
                if ($limitSurahs !== null && $sNum > $limitSurahs) {
                    continue;
                }
                $grouped[$sNum][$vNum][] = $vr;
            }

            // 2. Surahs & surah names.
            $counters = [
                'surahs' => 0,
                'verses' => 0,
                'ar_texts' => 0,
                'tr_translations' => 0,
                'transliterations' => 0,
                'mappings' => 0,
                'audio_assets' => 0,
            ];

            /** @var array<int, int> $surahNumToId */
            $surahNumToId = [];
            foreach ($surahsRaw as $sr) {
                $sNum = (int) ($sr['id'] ?? 0);
                if ($sNum < 1 || $sNum > 114) {
                    continue;
                }
                if ($limitSurahs !== null && $sNum > $limitSurahs) {
                    continue;
                }
                $vCount = isset($grouped[$sNum]) ? count($grouped[$sNum]) : max(1, (int) ($sr['verse_count'] ?? 1));
                $surahId = (int) $conn->table('quran_surahs')->where('number', $sNum)->value('id');
                if ($surahId === 0) {
                    $surahId = (int) $conn->table('quran_surahs')->insertGetId([
                        'public_id' => (string) Str::uuid(),
                        'number' => $sNum,
                        'canonical_verse_count' => $vCount,
                        'revelation_type' => null,
                    ]);
                    $counters['surahs']++;
                }
                $surahNumToId[$sNum] = $surahId;
            }

            foreach ($surahNamesRaw as $sn) {
                $sNum = (int) ($sn['surah_id'] ?? 0);
                if (! isset($surahNumToId[$sNum])) {
                    continue;
                }
                $langId = (int) ($sn['language_id'] ?? 0);
                $name = is_string($sn['name'] ?? null) ? trim($sn['name']) : '';
                if ($name === '') {
                    continue;
                }
                $locId = $langId === 2 ? $arLocaleId : ($langId === 1 ? $trLocaleId : 0);
                if ($locId === 0) {
                    continue;
                }
                $conn->insert(
                    "INSERT INTO quran_surah_names (surah_id, locale_id, name, name_kind) VALUES (?, ?, ?, 'primary') ON CONFLICT (surah_id, locale_id) WHERE name_kind = 'primary' DO NOTHING",
                    [$surahNumToId[$sNum], $locId, $name]
                );
            }

            // 3. Canonical verses + Arabic verbatim texts + Turkish meals + Latin/EN transliterations.
            foreach ($grouped as $sNum => $versesByNum) {
                if (! isset($surahNumToId[$sNum])) {
                    continue;
                }
                $surahId = $surahNumToId[$sNum];
                ksort($versesByNum);

                foreach ($versesByNum as $vNum => $entries) {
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
                        $counters['verses']++;
                    }

                    // Pass A: Find Arabic exact_text first so translations & transliterations link to canonical verse_text_id.
                    $verseTextId = (int) $conn->table('quran_verse_texts')
                        ->where('verse_id', $verseId)
                        ->where('version_id', $textVersionId)
                        ->value('id');
                    $verseTextHash = '';

                    foreach ($entries as $entry) {
                        if ((int) ($entry['language_id'] ?? 0) === 2) {
                            $exactText = trim((string) ($entry['text'] ?? ''));
                            if ($exactText === '') {
                                continue;
                            }
                            $verseTextHash = $this->normalizer->checksum($exactText);
                            if ($verseTextId === 0) {
                                $verseTextId = (int) $conn->table('quran_verse_texts')->insertGetId([
                                    'verse_id' => $verseId,
                                    'version_id' => $textVersionId,
                                    'exact_text' => $exactText,
                                    'normalized_search_text' => $this->normalizer->normalizeForSearch($exactText),
                                    'checksum' => $verseTextHash,
                                ]);
                                $counters['ar_texts']++;
                            }
                            $this->recordLegacyVerseMapping($conn, $sourceId, (string) ($entry['id'] ?? $sNum.':'.$vNum.':ar'), $verseId, $counters);
                        }
                    }

                    if ($verseTextId === 0) {
                        continue;
                    }
                    if ($verseTextHash === '') {
                        $verseTextHash = (string) $conn->table('quran_verse_texts')->where('id', $verseTextId)->value('checksum');
                    }

                    // Pass B: Turkish meals (language_id=1) & Latin/EN transliterations (language_id=3,4).
                    foreach ($entries as $entry) {
                        $langId = (int) ($entry['language_id'] ?? 0);
                        $text = trim((string) ($entry['text'] ?? ''));
                        if ($text === '' || $langId === 2) {
                            continue;
                        }

                        if ($langId === 1) {
                            // Turkish meal -> translation_targets/revisions/publications (ONLY if rights_state='verified' for publication!).
                            $bookId = (int) ($entry['book_id'] ?? 1);
                            $editionId = $legacyBookToEditionId[$bookId] ?? 0;
                            if ($editionId === 0) {
                                $code = 'legacy-tr-book-'.$bookId;
                                $editionId = (int) $conn->table('translation_editions')->insertGetId([
                                    'public_id' => (string) Str::uuid(),
                                    'locale_id' => $trLocaleId,
                                    'code' => $code,
                                    'kind' => 'import',
                                    'title' => 'Legacy Turkish Meal #'.$bookId,
                                    'license_id' => $licenseId,
                                    'state' => $editionState,
                                ]);
                                $legacyBookToEditionId[$bookId] = $editionId;
                            }

                            if ($rightsState === 'verified') {
                                $pub = $this->translations->publishImported([
                                    'verse_text_id' => $verseTextId,
                                    'edition_id' => $editionId,
                                    'locale_id' => $trLocaleId,
                                    'text' => $text,
                                    'source_text_hash' => $verseTextHash,
                                    'license_id' => $licenseId,
                                ]);
                                if ($pub['changed']) {
                                    $counters['tr_translations']++;
                                }
                            }
                            $this->recordLegacyVerseMapping($conn, $sourceId, (string) ($entry['id'] ?? $sNum.':'.$vNum.':tr:'.$bookId), $verseId, $counters);
                        } elseif ($langId === 4 || $langId === 3) {
                            // §4.7.1: Latin/EN phonetic reading -> quran_transliterations (NEVER translation_targets!).
                            $tSchemeId = $langId === 4 ? $trLatnSchemeId : $enLatnSchemeId;
                            $exists = $conn->table('quran_transliterations')
                                ->where('verse_text_id', $verseTextId)
                                ->where('scheme_id', $tSchemeId)
                                ->where('revision', 1)
                                ->exists();
                            if (! $exists) {
                                $conn->table('quran_transliterations')->insert([
                                    'verse_text_id' => $verseTextId,
                                    'scheme_id' => $tSchemeId,
                                    'text' => $text,
                                    'revision' => 1,
                                    'review_state' => 'verified',
                                ]);
                                $counters['transliterations']++;
                            }
                            $this->recordLegacyVerseMapping($conn, $sourceId, (string) ($entry['id'] ?? $sNum.':'.$vNum.':latn:'.$langId), $verseId, $counters);
                        }
                    }
                }
            }

            // 4. Optional legacy audio metadata indexing (ar/001.mp3..114.mp3 & tr/001.mp3..114.mp3 — 0 BLOB in DB!).
            $audioDir = is_string($options['audio_dir'] ?? null) && $options['audio_dir'] !== '' ? $options['audio_dir'] : null;
            if ($audioDir !== null && is_dir($audioDir)) {
                foreach (['ar', 'tr'] as $sub) {
                    $dir = $audioDir.'/'.$sub;
                    if (! is_dir($dir)) {
                        continue;
                    }
                    foreach (glob($dir.'/*.mp3') ?: [] as $mp3) {
                        $base = basename($mp3);
                        $sha = hash_file('sha256', $mp3);
                        if (! is_string($sha)) {
                            continue;
                        }
                        $storageKey = 'legacy/audio/'.$sub.'/'.$base;
                        $exists = $conn->table('media_assets')->where('storage_key', $storageKey)->exists();
                        if (! $exists) {
                            $conn->table('media_assets')->insert([
                                'public_id' => (string) Str::uuid(),
                                'sha256' => $sha,
                                'storage_key' => $storageKey,
                                'mime_type' => 'audio/mpeg',
                                'byte_size' => filesize($mp3) ?: 0,
                                'license_id' => $licenseId,
                                'source_version_id' => $sourceVersionId,
                                'rights_state' => $rightsState === 'verified' ? 'verified_mirror' : 'restricted',
                                'review_state' => 'verified',
                            ]);
                            $counters['audio_assets']++;
                        }
                    }
                }
            }

            return $counters;
        })();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function readJsonArray(string $path): array
    {
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new RuntimeException("Failed reading [{$path}].");
        }
        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($decoded)) {
            throw new RuntimeException("Expected JSON array in [{$path}].");
        }

        /** @var list<array<string, mixed>> $result */
        $result = array_values($decoded);

        return $result;
    }

    private function ensureLocale(Connection $conn, string $code, string $name, string $dir): int
    {
        $id = (int) $conn->table('locales')->where('code', $code)->value('id');
        if ($id === 0) {
            $id = (int) $conn->table('locales')->insertGetId([
                'code' => $code,
                'name' => $name,
                'direction' => $dir,
                'enabled' => true,
            ]);
        }

        return $id;
    }

    private function ensureTransliterationScheme(Connection $conn, string $code, int $localeId, string $desc): int
    {
        $id = (int) $conn->table('transliteration_schemes')->where('code', $code)->value('id');
        if ($id === 0) {
            $id = (int) $conn->table('transliteration_schemes')->insertGetId([
                'code' => $code,
                'locale_id' => $localeId,
                'script_code' => 'Latn',
                'rules_version' => 'v1',
                'description' => $desc,
            ]);
        }

        return $id;
    }

    /**
     * @param  array<string, int>  $counters
     */
    private function recordLegacyVerseMapping(Connection $conn, int $sourceId, string $extId, int $verseId, array &$counters): void
    {
        $exists = $conn->table('import_mappings')
            ->where('source_id', $sourceId)
            ->where('source_table', 'verses')
            ->where('external_id', $extId)
            ->where('target_type', 'quran_verse')
            ->exists();

        if (! $exists) {
            $conn->table('import_mappings')->insert([
                'source_id' => $sourceId,
                'source_table' => 'verses',
                'external_id' => $extId,
                'target_type' => 'quran_verse',
                'target_id' => $verseId,
            ]);
            $counters['mappings']++;
        }
    }
}
