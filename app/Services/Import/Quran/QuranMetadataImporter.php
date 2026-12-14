<?php

declare(strict_types=1);

namespace App\Services\Import\Quran;

use Database\Seeders\QuranDivisionTypesSeeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class QuranMetadataImporter
{
    /**
     * Import language-independent Qur'an metadata (revelation schemes, surah counts, Mushaf layouts,
     * divisions/segments with offset validation, sajdah markers, and corpus statistics).
     *
     * @param  array<string, mixed>  $data
     * @return array{revelation_schemes: int, surah_revelations: int, surah_counts: int, layouts: int, divisions: int, segments: int, sajdah_markers: int}
     */
    public function import(array $data): array
    {
        $conn = DB::connection('pgsql_direct');

        return $conn->transaction(function () use ($conn, $data): array {
            QuranDivisionTypesSeeder::seedOnConnection('pgsql_direct');

            /** @var array<int, object> $surahsByNumber */
            $surahsByNumber = [];
            foreach ($conn->table('quran_surahs')->get(['id', 'number', 'canonical_verse_count']) as $s) {
                $surahsByNumber[(int) $s->number] = $s;
            }

            /** @var array<string, int> $divTypeIds */
            $divTypeIds = [];
            foreach ($conn->table('quran_division_types')->get(['id', 'code']) as $dt) {
                $divTypeIds[(string) $dt->code] = (int) $dt->id;
            }

            $counters = [
                'revelation_schemes' => 0,
                'surah_revelations' => 0,
                'surah_counts' => 0,
                'layouts' => 0,
                'divisions' => 0,
                'segments' => 0,
                'sajdah_markers' => 0,
            ];

            // 1. Revelation schemes & surah revelations (NEVER auto-copied to verse revelations — §4.5.3).
            foreach (is_array($data['revelation_schemes'] ?? null) ? $data['revelation_schemes'] : [] as $scheme) {
                if (! is_array($scheme)) {
                    continue;
                }
                $code = (string) ($scheme['code'] ?? '');
                $title = (string) ($scheme['title'] ?? $code);
                $schemeId = (int) $conn->table('quran_revelation_schemes')->where('code', $code)->value('id');
                if ($schemeId === 0) {
                    $schemeId = (int) $conn->table('quran_revelation_schemes')->insertGetId([
                        'code' => $code,
                        'title' => $title,
                        'review_state' => 'verified',
                    ]);
                }
                $counters['revelation_schemes']++;

                foreach (is_array($scheme['surahs'] ?? null) ? $scheme['surahs'] : [] as $sr) {
                    if (! is_array($sr)) {
                        continue;
                    }
                    $sNum = (int) ($sr['surah_number'] ?? 0);
                    if (! isset($surahsByNumber[$sNum])) {
                        throw new RuntimeException("Surah #{$sNum} not found for revelation scheme [{$code}].");
                    }
                    $surahId = (int) $surahsByNumber[$sNum]->id;

                    $conn->table('quran_surah_revelations')->upsert(
                        [[
                            'surah_id' => $surahId,
                            'scheme_id' => $schemeId,
                            'revelation_order' => isset($sr['revelation_order']) ? (int) $sr['revelation_order'] : null,
                            'revelation_type' => (string) ($sr['revelation_type'] ?? 'unknown'),
                            'original_statement' => isset($sr['original_statement']) ? (string) $sr['original_statement'] : null,
                            'review_state' => 'verified',
                        ]],
                        ['surah_id', 'scheme_id'],
                        ['revelation_order', 'revelation_type', 'original_statement', 'review_state']
                    );
                    $counters['surah_revelations']++;
                }
            }

            // 2. Surah counts reconciled against canonical_verse_count when scheme is canonical.
            foreach (is_array($data['surah_counts'] ?? null) ? $data['surah_counts'] : [] as $sc) {
                if (! is_array($sc)) {
                    continue;
                }
                $sNum = (int) ($sc['surah_number'] ?? 0);
                $schemeCode = (string) ($sc['numbering_scheme_code'] ?? '');
                $verseCount = (int) ($sc['verse_count'] ?? 0);
                $enforceCanonical = (bool) ($sc['enforce_canonical_match'] ?? true);

                if (! isset($surahsByNumber[$sNum])) {
                    throw new RuntimeException("Surah #{$sNum} not found for surah_counts.");
                }
                $surah = $surahsByNumber[$sNum];
                if ($enforceCanonical && $verseCount !== (int) $surah->canonical_verse_count) {
                    throw new RuntimeException("Surah #{$sNum} count mismatch: {$verseCount} != canonical {$surah->canonical_verse_count}.");
                }

                $numSchemeId = (int) $conn->table('quran_numbering_schemes')->where('code', $schemeCode)->value('id');
                if ($numSchemeId === 0) {
                    throw new RuntimeException("Numbering scheme [{$schemeCode}] not found.");
                }

                $conn->table('quran_surah_counts')->upsert(
                    [[
                        'surah_id' => (int) $surah->id,
                        'numbering_scheme_id' => $numSchemeId,
                        'verse_count' => $verseCount,
                    ]],
                    ['surah_id', 'numbering_scheme_id'],
                    ['verse_count']
                );
                $counters['surah_counts']++;
            }

            // 3. Mushaf layouts, divisions, and offset-validated segments.
            foreach (is_array($data['layouts'] ?? null) ? $data['layouts'] : [] as $layout) {
                if (! is_array($layout)) {
                    continue;
                }
                $layoutCode = (string) ($layout['code'] ?? '');
                $textVersionId = (int) ($layout['text_version_id'] ?? 0);
                $layoutId = (int) $conn->table('quran_mushaf_layouts')->where('code', $layoutCode)->value('id');
                if ($layoutId === 0) {
                    $layoutId = (int) $conn->table('quran_mushaf_layouts')->insertGetId([
                        'code' => $layoutCode,
                        'text_version_id' => $textVersionId,
                        'review_state' => 'verified',
                    ]);
                }
                $counters['layouts']++;

                foreach (is_array($layout['divisions'] ?? null) ? $layout['divisions'] : [] as $div) {
                    if (! is_array($div)) {
                        continue;
                    }
                    $typeCode = (string) ($div['type'] ?? '');
                    $typeId = $divTypeIds[$typeCode] ?? 0;
                    if ($typeId === 0) {
                        throw new RuntimeException("Unknown division type [{$typeCode}].");
                    }
                    $divNum = (int) ($div['number'] ?? 0);
                    $divId = (int) $conn->table('quran_divisions')
                        ->where('layout_id', $layoutId)
                        ->where('type_id', $typeId)
                        ->where('number', $divNum)
                        ->value('id');
                    if ($divId === 0) {
                        $divId = (int) $conn->table('quran_divisions')->insertGetId([
                            'layout_id' => $layoutId,
                            'type_id' => $typeId,
                            'number' => $divNum,
                        ]);
                    }
                    $counters['divisions']++;

                    foreach (is_array($div['segments'] ?? null) ? $div['segments'] : [] as $seg) {
                        if (! is_array($seg)) {
                            continue;
                        }
                        $verseTextId = (int) ($seg['verse_text_id'] ?? 0);
                        $ordinal = (int) ($seg['ordinal'] ?? 0);
                        $startOffset = isset($seg['start_offset']) ? (int) $seg['start_offset'] : null;
                        $endOffset = isset($seg['end_offset']) ? (int) $seg['end_offset'] : null;
                        $offsetConv = isset($seg['offset_convention']) ? (string) $seg['offset_convention'] : null;

                        if ($startOffset !== null && $endOffset !== null) {
                            $exactText = (string) $conn->table('quran_verse_texts')->where('id', $verseTextId)->value('exact_text');
                            $len = mb_strlen($exactText, 'UTF-8');
                            if ($startOffset < 0 || $endOffset > $len || $startOffset >= $endOffset) {
                                throw new RuntimeException("Invalid segment offsets [{$startOffset}..{$endOffset}] for verse_text_id={$verseTextId} (len={$len}).");
                            }
                        }

                        $conn->table('quran_division_segments')->upsert(
                            [[
                                'division_id' => $divId,
                                'layout_id' => $layoutId,
                                'text_version_id' => $textVersionId,
                                'verse_text_id' => $verseTextId,
                                'ordinal' => $ordinal,
                                'start_offset' => $startOffset,
                                'end_offset' => $endOffset,
                                'offset_convention' => $offsetConv,
                            ]],
                            ['division_id', 'ordinal'],
                            ['verse_text_id', 'start_offset', 'end_offset', 'offset_convention']
                        );
                        $counters['segments']++;
                    }
                }
            }

            // 4. Sajdah markers.
            foreach (is_array($data['sajdah_markers'] ?? null) ? $data['sajdah_markers'] : [] as $sm) {
                if (! is_array($sm)) {
                    continue;
                }
                $conn->table('quran_sajdah_markers')->insert([
                    'verse_id' => (int) ($sm['verse_id'] ?? 0),
                    'layout_id' => isset($sm['layout_id']) ? (int) $sm['layout_id'] : null,
                    'classification' => isset($sm['classification']) ? (string) $sm['classification'] : null,
                    'review_state' => 'verified',
                ]);
                $counters['sajdah_markers']++;
            }

            return $counters;
        });
    }
}
