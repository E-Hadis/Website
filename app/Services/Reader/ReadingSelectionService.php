<?php

declare(strict_types=1);

namespace App\Services\Reader;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use InvalidArgumentException;
use Throwable;

/**
 * Shared mixed-language & mixed-source reader (TASK-0703).
 * Supports typed refs: `t-{edition_id}` (meal/translation) and `w-{work_id}` (tafsir/commentary).
 * Preserves exact order & selection independently of UI locale; warm reads execute 0 SQL & 0 Typesense.
 */
final class ReadingSelectionService
{
    public const MAX_REFS = 8;

    /**
     * Parse typed reference list like "t-1,t-2,w-10,w-11".
     *
     * @return list<array{type: 't'|'w', id: int, ref: string}>
     */
    public function parseTypedRefs(string $raw): array
    {
        $tokens = array_values(array_filter(array_map('trim', explode(',', $raw)), static fn (string $t): bool => $t !== ''));
        if ($tokens === []) {
            throw new InvalidArgumentException('At least one typed source reference (t-{id} or w-{id}) is required.');
        }

        $parsed = [];
        $seen = [];
        foreach ($tokens as $tok) {
            if (preg_match('/^(t|w)-([1-9][0-9]*)$/', strtolower($tok), $m) !== 1) {
                throw new InvalidArgumentException("Invalid typed source reference [{$tok}]. Expected t-{id} or w-{id}.");
            }
            $canonical = $m[1].'-'.$m[2];
            if (isset($seen[$canonical])) {
                continue;
            }
            $seen[$canonical] = true;
            /** @var 't'|'w' $type */
            $type = $m[1];
            $parsed[] = ['type' => $type, 'id' => (int) $m[2], 'ref' => $canonical];
        }

        if (count($parsed) > self::MAX_REFS) {
            throw new InvalidArgumentException('Maximum '.self::MAX_REFS.' sources allowed in a single reading selection.');
        }

        return $parsed;
    }

    /**
     * Resolve mixed translations + tafsirs for a verse; order-preserving ETag & Redis L1 cache (0 SQL warm).
     *
     * @param  list<array{type: 't'|'w', id: int, ref: string}>  $refs
     * @return array{cache_hit: bool, etag: string, surah: int, verse: int, refs: list<string>, items: list<array<string, mixed>>}
     */
    public function readVerseSelection(int $surahNumber, int $verseNumber, array $refs): array
    {
        $refList = array_map(static fn (array $r): string => $r['ref'], $refs);
        $sig = "{$surahNumber}:{$verseNumber}:".implode(',', $refList);
        $cacheKey = 'eh:reader:v1:verse:'.hash('sha256', $sig);

        try {
            $cached = Redis::connection('cache')->command('get', [$cacheKey]);
            if (is_string($cached) && $cached !== '') {
                /** @var array{cache_hit: bool, etag: string, surah: int, verse: int, refs: list<string>, items: list<array<string, mixed>>} $decoded */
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

        $tIds = [];
        $wIds = [];
        foreach ($refs as $r) {
            if ($r['type'] === 't') {
                $tIds[] = $r['id'];
            } else {
                $wIds[] = $r['id'];
            }
        }

        $byRef = [];
        if ($verse !== null) {
            $verseId = (int) $verse->id;

            if ($tIds !== []) {
                $tRows = $conn->table('translation_targets as tt')
                    ->join('quran_verse_texts as qvt', 'qvt.id', '=', 'tt.verse_text_id')
                    ->join('translation_publications as tp', 'tp.target_id', '=', 'tt.id')
                    ->join('translation_revisions as tr', 'tr.id', '=', 'tp.current_revision_id')
                    ->join('translation_editions as te', 'te.id', '=', 'tt.edition_id')
                    ->join('locales as l', 'l.id', '=', 'tt.locale_id')
                    ->where('qvt.verse_id', $verseId)
                    ->whereIn('tt.edition_id', $tIds)
                    ->get(['tt.edition_id', 'te.title', 'l.code as locale', 'tr.text', 'tr.content_hash']);

                foreach ($tRows as $row) {
                    $ref = 't-'.(int) $row->edition_id;
                    $byRef[$ref] = [
                        'ref' => $ref,
                        'kind' => 'translation',
                        'locale' => (string) $row->locale,
                        'title' => (string) $row->title,
                        'body' => (string) $row->text,
                        'is_translation' => true,
                        'content_hash' => (string) $row->content_hash,
                    ];
                }
            }

            if ($wIds !== []) {
                // Multi-verse tafsir entries attached to this verse via tafsir_verses (zero text duplication!)
                $wRows = $conn->table('tafsir_entries as te')
                    ->join('tafsir_verses as tv', 'tv.tafsir_entry_id', '=', 'te.id')
                    ->join('locales as l', 'l.id', '=', 'te.locale_id')
                    ->where('tv.verse_id', $verseId)
                    ->whereIn('te.work_id', $wIds)
                    ->where('te.rights_state', 'approved')
                    ->get(['te.id', 'te.work_id', 'te.title', 'te.body', 'te.is_translation', 'te.content_hash', 'l.code as locale']);

                foreach ($wRows as $row) {
                    $ref = 'w-'.(int) $row->work_id;
                    $byRef[$ref] = [
                        'ref' => $ref,
                        'kind' => 'tafsir',
                        'entry_id' => (int) $row->id,
                        'locale' => (string) $row->locale,
                        'title' => (string) ($row->title ?? 'Tafsir #'.(int) $row->work_id),
                        'body' => (string) $row->body,
                        'is_translation' => (bool) $row->is_translation,
                        'content_hash' => (string) $row->content_hash,
                    ];
                }
            }
        }

        // Preserve exact caller order
        $items = [];
        foreach ($refList as $ref) {
            if (isset($byRef[$ref])) {
                $items[] = $byRef[$ref];
            }
        }

        $digest = hash('sha256', json_encode(['refs' => $refList, 'items' => $items], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $etag = '"rdr-'.substr($digest, 0, 16).'"';

        $payload = [
            'cache_hit' => false,
            'etag' => $etag,
            'surah' => $surahNumber,
            'verse' => $verseNumber,
            'refs' => $refList,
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

    /**
     * Save private user reading preferences (TASK-0703).
     *
     * @param  list<int>  $localeIds
     * @param  list<array{type: 't'|'w', id: int}>  $editions
     */
    public function saveUserPreferences(
        int $userId,
        array $localeIds,
        array $editions,
        string $viewMode = 'stacked',
        bool $showArabic = true,
        bool $showTransliteration = false,
        bool $showWarnings = true,
    ): void {
        $conn = DB::connection('pgsql_direct');

        $conn->transaction(static function () use ($conn, $userId, $localeIds, $editions, $viewMode, $showArabic, $showTransliteration, $showWarnings): void {
            $conn->table('user_reading_preferences')->upsert([
                'user_id' => $userId,
                'default_view_mode' => $viewMode,
                'show_arabic' => $showArabic,
                'show_transliteration' => $showTransliteration,
                'show_warnings' => $showWarnings,
                'created_at' => now(),
                'updated_at' => now(),
            ], ['user_id'], ['default_view_mode', 'show_arabic', 'show_transliteration', 'show_warnings', 'updated_at']);

            $conn->table('user_reading_preference_locales')->where('user_id', $userId)->delete();
            foreach (array_values(array_unique($localeIds)) as $idx => $locId) {
                $conn->table('user_reading_preference_locales')->insert([
                    'user_id' => $userId,
                    'locale_id' => $locId,
                    'sort_order' => $idx,
                ]);
            }

            $conn->table('user_reading_preference_editions')->where('user_id', $userId)->delete();
            foreach (array_slice($editions, 0, self::MAX_REFS) as $idx => $ed) {
                $conn->table('user_reading_preference_editions')->insert([
                    'user_id' => $userId,
                    'ref_type' => $ed['type'],
                    'ref_id' => $ed['id'],
                    'sort_order' => $idx,
                ]);
            }
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function getUserPreferences(int $userId): array
    {
        $conn = DB::connection('pgsql_direct');
        $pref = $conn->table('user_reading_preferences')->where('user_id', $userId)->first();
        $locales = $conn->table('user_reading_preference_locales')
            ->where('user_id', $userId)
            ->orderBy('sort_order')
            ->pluck('locale_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
        $editions = $conn->table('user_reading_preference_editions')
            ->where('user_id', $userId)
            ->orderBy('sort_order')
            ->get(['ref_type', 'ref_id'])
            ->map(static fn ($r): string => $r->ref_type.'-'.$r->ref_id)
            ->all();

        return [
            'default_view_mode' => $pref !== null ? (string) $pref->default_view_mode : 'stacked',
            'show_arabic' => $pref !== null ? (bool) $pref->show_arabic : true,
            'show_transliteration' => $pref !== null ? (bool) $pref->show_transliteration : false,
            'show_warnings' => $pref !== null ? (bool) $pref->show_warnings : true,
            'locale_ids' => $locales,
            'refs' => $editions,
        ];
    }
}
