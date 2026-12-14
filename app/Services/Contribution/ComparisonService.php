<?php

declare(strict_types=1);

namespace App\Services\Contribution;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use InvalidArgumentException;
use Throwable;

/**
 * Multi-lingual / multi-edition translation comparison service (TASK-0606).
 * Enforces max 8 sources, preserves caller order (order-sensitive ETag),
 * and serves warm reads from Redis with 0 SQL and 0 Typesense.
 */
final class ComparisonService
{
    public const MAX_SOURCES = 8;

    /**
     * @param  list<int>  $editionIds  Ordered list of translation_edition IDs (max 8)
     * @return array{cache_hit: bool, etag: string, surah: int, verse: int, edition_order: list<int>, items: list<array<string, mixed>>}
     */
    public function compareVerseEditions(int $surahNumber, int $verseNumber, array $editionIds): array
    {
        $max = max(1, (int) config('contributions.max_compare_sources', self::MAX_SOURCES));
        $ordered = array_values(array_unique(array_filter($editionIds, static fn (int $id): bool => $id > 0)));

        if ($ordered === []) {
            throw new InvalidArgumentException('At least one edition ID is required for comparison.');
        }

        if (count($ordered) > $max) {
            throw new InvalidArgumentException("Maximum {$max} sources allowed per comparison.");
        }

        // Order-sensitive cache key & ETag: [E1, E2] !== [E2, E1] (§5.3, TASK-0606)
        $orderSig = implode(',', $ordered);
        $cacheKey = 'eh:cmp:v1:verse:'.hash('sha256', "{$surahNumber}:{$verseNumber}:{$orderSig}");

        try {
            $cached = Redis::connection('cache')->command('get', [$cacheKey]);
            if (is_string($cached) && $cached !== '') {
                /** @var array{cache_hit: bool, etag: string, surah: int, verse: int, edition_order: list<int>, items: list<array<string, mixed>>} $decoded */
                $decoded = json_decode($cached, true, 512, JSON_THROW_ON_ERROR);
                $decoded['cache_hit'] = true;

                return $decoded;
            }
        } catch (Throwable) {
        }

        $conn = DB::connection('pgsql_direct');
        $verse = $conn->table('quran_verses as qv')
            ->join('quran_surahs as qs', 'qs.id', '=', 'qv.surah_id')
            ->where('qs.number', $surahNumber)
            ->where('qv.verse_number', $verseNumber)
            ->first(['qv.id']);

        $itemsByEdition = [];
        if ($verse !== null) {
            $rows = $conn->table('translation_targets as tt')
                ->join('quran_verse_texts as qvt', 'qvt.id', '=', 'tt.verse_text_id')
                ->join('translation_publications as tp', 'tp.target_id', '=', 'tt.id')
                ->join('translation_revisions as tr', 'tr.id', '=', 'tp.current_revision_id')
                ->join('translation_editions as te', 'te.id', '=', 'tt.edition_id')
                ->join('locales as l', 'l.id', '=', 'tt.locale_id')
                ->where('qvt.verse_id', (int) $verse->id)
                ->whereIn('tt.edition_id', $ordered)
                ->get([
                    'tt.edition_id',
                    'te.title as edition_title',
                    'l.code as locale',
                    'tr.text',
                    'tp.publication_version',
                    'tr.content_hash',
                ]);

            foreach ($rows as $row) {
                $itemsByEdition[(int) $row->edition_id] = [
                    'edition_id' => (int) $row->edition_id,
                    'edition_title' => (string) $row->edition_title,
                    'locale' => (string) $row->locale,
                    'text' => (string) $row->text,
                    'publication_version' => (int) $row->publication_version,
                    'content_hash' => (string) $row->content_hash,
                ];
            }
        }

        // Preserve exact caller order
        $items = [];
        foreach ($ordered as $edId) {
            if (isset($itemsByEdition[$edId])) {
                $items[] = $itemsByEdition[$edId];
            }
        }

        $digest = hash('sha256', json_encode(['order' => $ordered, 'items' => $items], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $etag = '"cmp-'.substr($digest, 0, 16).'"';

        $payload = [
            'cache_hit' => false,
            'etag' => $etag,
            'surah' => $surahNumber,
            'verse' => $verseNumber,
            'edition_order' => $ordered,
            'items' => $items,
        ];

        try {
            Redis::connection('cache')->command('setex', [
                $cacheKey,
                random_int(300, 900),
                json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            ]);
        } catch (Throwable) {
        }

        return $payload;
    }
}
