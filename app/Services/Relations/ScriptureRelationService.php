<?php

declare(strict_types=1);

namespace App\Services\Relations;

use Database\Seeders\ScriptureRelationTypeSeeder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class ScriptureRelationService
{
    /**
     * Attach a hadith or narration to one or more surahs idempotently.
     * Surah-level links NEVER auto-copy to verses (§4.5.0).
     *
     * @param  list<int>  $surahIds
     * @param  array{citation_id?: ?int, scholar_id?: ?int, raw_record_id?: ?int, origin?: string, original_statement?: ?string, explanation?: ?string, review_state?: string}|null  $evidence
     * @return list<int> Relation IDs
     */
    public function attachToSurahs(
        ?int $hadithId,
        ?int $narrationId,
        array $surahIds,
        string $typeCode,
        ?array $evidence = null,
    ): array {
        $this->assertSingleHadithTarget($hadithId, $narrationId);
        $type = $this->resolveType($typeCode, 'surah');
        $reviewState = $evidence['review_state'] ?? ($evidence !== null && ($evidence['citation_id'] ?? null) !== null ? 'verified' : 'draft');

        $conn = DB::connection('pgsql_direct');

        return $conn->transaction(function () use ($conn, $hadithId, $narrationId, $surahIds, $type, $evidence, $reviewState): array {
            $ids = [];
            foreach (array_values(array_unique($surahIds)) as $surahId) {
                $existing = $conn->table('hadith_surah_relations')
                    ->where('surah_id', $surahId)
                    ->where('relation_type_id', (int) $type->id)
                    ->when($hadithId !== null, static fn ($q) => $q->where('hadith_id', $hadithId))
                    ->when($narrationId !== null, static fn ($q) => $q->where('narration_id', $narrationId))
                    ->value('id');

                $relId = $existing !== null
                    ? (int) $existing
                    : (int) $conn->table('hadith_surah_relations')->insertGetId([
                        'surah_id' => $surahId,
                        'hadith_id' => $hadithId,
                        'narration_id' => $narrationId,
                        'relation_type_id' => (int) $type->id,
                        'review_state' => $reviewState,
                    ]);

                if ($evidence !== null) {
                    $conn->table('scripture_relation_evidence')->insert([
                        'hadith_surah_relation_id' => $relId,
                        'citation_id' => $evidence['citation_id'] ?? null,
                        'scholar_id' => $evidence['scholar_id'] ?? null,
                        'raw_record_id' => $evidence['raw_record_id'] ?? null,
                        'origin' => $evidence['origin'] ?? 'editorial',
                        'original_statement' => $evidence['original_statement'] ?? null,
                        'explanation' => $evidence['explanation'] ?? null,
                        'review_state' => $reviewState,
                    ]);
                }

                $ids[] = $relId;
            }

            return $ids;
        });
    }

    /**
     * Attach a hadith or narration to one or more verses idempotently.
     * Verse-level links NEVER become direct surah links (§4.5.0).
     *
     * @param  list<int>  $verseIds
     * @param  array{citation_id?: ?int, scholar_id?: ?int, raw_record_id?: ?int, origin?: string, original_statement?: ?string, explanation?: ?string, review_state?: string}|null  $evidence
     * @return list<int> Relation IDs
     */
    public function attachToVerses(
        ?int $hadithId,
        ?int $narrationId,
        array $verseIds,
        string $typeCode,
        ?array $evidence = null,
    ): array {
        $this->assertSingleHadithTarget($hadithId, $narrationId);
        $type = $this->resolveType($typeCode, 'verse');
        $reviewState = $evidence['review_state'] ?? ($evidence !== null && ($evidence['citation_id'] ?? null) !== null ? 'verified' : 'draft');

        $conn = DB::connection('pgsql_direct');

        return $conn->transaction(function () use ($conn, $hadithId, $narrationId, $verseIds, $type, $evidence, $reviewState): array {
            $ids = [];
            foreach (array_values(array_unique($verseIds)) as $verseId) {
                $existing = $conn->table('hadith_verse_relations')
                    ->where('verse_id', $verseId)
                    ->where('relation_type_id', (int) $type->id)
                    ->when($hadithId !== null, static fn ($q) => $q->where('hadith_id', $hadithId))
                    ->when($narrationId !== null, static fn ($q) => $q->where('narration_id', $narrationId))
                    ->value('id');

                $relId = $existing !== null
                    ? (int) $existing
                    : (int) $conn->table('hadith_verse_relations')->insertGetId([
                        'verse_id' => $verseId,
                        'hadith_id' => $hadithId,
                        'narration_id' => $narrationId,
                        'relation_type_id' => (int) $type->id,
                        'review_state' => $reviewState,
                    ]);

                if ($evidence !== null) {
                    $conn->table('scripture_relation_evidence')->insert([
                        'hadith_verse_relation_id' => $relId,
                        'citation_id' => $evidence['citation_id'] ?? null,
                        'scholar_id' => $evidence['scholar_id'] ?? null,
                        'raw_record_id' => $evidence['raw_record_id'] ?? null,
                        'origin' => $evidence['origin'] ?? 'editorial',
                        'original_statement' => $evidence['original_statement'] ?? null,
                        'explanation' => $evidence['explanation'] ?? null,
                        'review_state' => $reviewState,
                    ]);
                }

                $ids[] = $relId;
            }

            return $ids;
        });
    }

    /**
     * Attach a verse-to-verse relation. Symmetric types normalize to canonical order (from < to).
     */
    public function attachVerseRelation(int $fromVerseId, int $toVerseId, string $typeCode, string $reviewState = 'draft'): int
    {
        if ($fromVerseId === $toVerseId) {
            throw new InvalidArgumentException('Cannot link a verse to itself.');
        }

        $type = $this->resolveType($typeCode, 'verse_verse');
        if ((string) $type->directionality === 'symmetric' && $fromVerseId > $toVerseId) {
            [$fromVerseId, $toVerseId] = [$toVerseId, $fromVerseId];
        }

        $conn = DB::connection('pgsql_direct');
        $existing = $conn->table('verse_relations')
            ->where('from_verse_id', $fromVerseId)
            ->where('to_verse_id', $toVerseId)
            ->where('relation_type_id', (int) $type->id)
            ->value('id');

        if ($existing !== null) {
            return (int) $existing;
        }

        return (int) $conn->table('verse_relations')->insertGetId([
            'from_verse_id' => $fromVerseId,
            'to_verse_id' => $toVerseId,
            'relation_type_id' => (int) $type->id,
            'review_state' => $reviewState,
        ]);
    }

    private function assertSingleHadithTarget(?int $hadithId, ?int $narrationId): void
    {
        if (($hadithId === null && $narrationId === null) || ($hadithId !== null && $narrationId !== null)) {
            throw new InvalidArgumentException('Exactly one of hadith_id or narration_id must be provided.');
        }
    }

    private function resolveType(string $code, string $expectedScope): object
    {
        $conn = DB::connection('pgsql_direct');
        $type = $conn->table('scripture_relation_types')->where('code', $code)->first(['id', 'target_scope', 'directionality']);
        if ($type === null) {
            ScriptureRelationTypeSeeder::seedOnConnection('pgsql_direct');
            $type = $conn->table('scripture_relation_types')->where('code', $code)->first(['id', 'target_scope', 'directionality']);
        }

        if ($type === null) {
            throw new InvalidArgumentException("Unknown scripture relation type [{$code}].");
        }

        if ((string) $type->target_scope !== $expectedScope) {
            throw new InvalidArgumentException("Relation type [{$code}] has scope [{$type->target_scope}], expected [{$expectedScope}].");
        }

        return $type;
    }
}
