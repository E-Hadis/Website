<?php

declare(strict_types=1);

namespace App\Services\Search;

use App\Services\Quran\ArabicTextNormalizer;
use Illuminate\Support\Facades\DB;

final class SearchDocumentBuilder
{
    public function __construct(
        private readonly ArabicTextNormalizer $normalizer = new ArabicTextNormalizer,
    ) {}

    /**
     * Build a role/grade-aware search document for a published hadith (§7.1, TASK-0502).
     * Returns null if hadith is not published (draft/withdrawn NEVER indexed).
     *
     * @return array<string, mixed>|null
     */
    public function buildHadithDocument(int $hadithId, string $locale = 'ar'): ?array
    {
        $conn = DB::connection('pgsql_direct');
        $hadith = $conn->table('hadiths')->where('id', $hadithId)->first();
        if ($hadith === null || (string) $hadith->state !== 'published') {
            return null;
        }

        $body = '';
        if ($hadith->preferred_text_id !== null) {
            $body = (string) ($conn->table('hadith_texts')->where('id', $hadith->preferred_text_id)->value('original_text') ?? '');
        }

        $narrationIds = $conn->table('hadith_group_members')
            ->where('hadith_id', $hadithId)
            ->pluck('narration_id')
            ->map(static fn (mixed $v): int => (int) $v)
            ->all();

        $gradeCodes = $conn->table('hadith_gradings as hg')
            ->join('grade_terms as gt', 'gt.id', '=', 'hg.grade_term_id')
            ->where(static function ($q) use ($hadithId, $narrationIds): void {
                $q->where('hg.hadith_id', $hadithId);
                if ($narrationIds !== []) {
                    $q->orWhereIn('hg.narration_id', $narrationIds);
                }
            })
            ->distinct()
            ->pluck('gt.code')
            ->map(static fn (mixed $v): string => (string) $v)
            ->all();

        // Missing grade is explicitly indexed as ['unknown'], NEVER ['daif'] (§4.1.1 / §4.4).
        if ($gradeCodes === []) {
            $gradeCodes = ['unknown'];
        }

        $classCodes = $conn->table('hadith_classifications as hc')
            ->join('classification_terms as ct', 'ct.id', '=', 'hc.term_id')
            ->where(static function ($q) use ($hadithId, $narrationIds): void {
                $q->where('hc.hadith_id', $hadithId);
                if ($narrationIds !== []) {
                    $q->orWhereIn('hc.narration_id', $narrationIds);
                }
            })
            ->distinct()
            ->pluck('ct.code')
            ->map(static fn (mixed $v): string => (string) $v)
            ->all();

        $topicIds = $conn->table('hadith_topics')
            ->where('hadith_id', $hadithId)
            ->pluck('topic_id')
            ->map(static fn (mixed $v): string => (string) $v)
            ->all();

        // Separate narrator_ids vs companion_ids vs author_ids from isnad_nodes (§7.1).
        $narratorIds = [];
        $companionIds = [];
        $authorIds = [];
        $hasIsnad = false;

        if ($narrationIds !== []) {
            $nodes = $conn->table('isnad_nodes as n')
                ->join('isnad_chains as ic', 'ic.id', '=', 'n.chain_id')
                ->whereIn('ic.narration_id', $narrationIds)
                ->whereNotNull('n.person_id')
                ->get(['n.person_id', 'n.node_role']);

            $hasIsnad = $nodes->isNotEmpty();
            foreach ($nodes as $n) {
                $pid = (string) $n->person_id;
                match ((string) $n->node_role) {
                    'author' => $authorIds[$pid] = $pid,
                    'companion' => $companionIds[$pid] = $pid,
                    default => $narratorIds[$pid] = $pid,
                };
            }
        }

        return [
            'id' => 'hadith:'.$hadithId.':'.$locale,
            'entity_type' => 'hadith',
            'entity_id' => $hadithId,
            'public_id' => (string) $hadith->public_id,
            'locale' => $locale,
            'title' => (string) $hadith->global_number,
            'body' => $body,
            'normalized_body' => $this->normalizer->normalizeForSearch($body),
            'exact_number' => (string) $hadith->global_number,
            'grade_codes' => array_values($gradeCodes),
            'classification_codes' => array_values($classCodes),
            'author_ids' => array_values($authorIds),
            'narrator_ids' => array_values($narratorIds),
            'companion_ids' => array_values($companionIds),
            'topic_ids' => array_values($topicIds),
            'content_locales' => [$locale],
            'has_isnad' => $hasIsnad,
            'popularity_score' => max(1, count($narrationIds)),
            'updated_at_ts' => time(),
        ];
    }

    /**
     * Build an edition-aware search document for a Qur'an verse (Arabic exact/normalized OR a specific meal edition).
     *
     * @return array<string, mixed>|null
     */
    public function buildQuranVerseDocument(int $verseId, string $locale, ?int $editionId = null): ?array
    {
        $conn = DB::connection('pgsql_direct');
        $verse = $conn->table('quran_verses as qv')
            ->join('quran_surahs as qs', 'qs.id', '=', 'qv.surah_id')
            ->where('qv.id', $verseId)
            ->first(['qv.id', 'qv.public_id', 'qv.verse_number', 'qs.number as surah_number']);

        if ($verse === null) {
            return null;
        }

        $exactRef = $verse->surah_number.':'.$verse->verse_number;
        $topicIds = $conn->table('verse_topics')
            ->where('verse_id', $verseId)
            ->pluck('topic_id')
            ->map(static fn (mixed $v): string => (string) $v)
            ->all();

        if ($editionId !== null) {
            $meal = $conn->table('quran_translations')
                ->where('surah_id', (int) $conn->table('quran_surahs')->where('number', $verse->surah_number)->value('id'))
                ->where('verse_number', $verse->verse_number)
                ->where('edition_id', $editionId)
                ->first(['text']);

            if ($meal === null) {
                return null;
            }

            $text = (string) $meal->text;

            return [
                'id' => 'quran_verse:'.$verseId.':ed'.$editionId,
                'entity_type' => 'quran_verse',
                'entity_id' => $verseId,
                'public_id' => (string) $verse->public_id,
                'locale' => $locale,
                'title' => $exactRef,
                'body' => $text,
                'normalized_body' => mb_strtolower($text, 'UTF-8'),
                'exact_number' => $exactRef,
                'surah_number' => (int) $verse->surah_number,
                'verse_number' => (int) $verse->verse_number,
                'edition_ids' => [(string) $editionId],
                'topic_ids' => array_values($topicIds),
                'content_locales' => [$locale],
                'popularity_score' => 100,
                'updated_at_ts' => time(),
            ];
        }

        $arText = $conn->table('quran_verse_texts')
            ->where('verse_id', $verseId)
            ->orderBy('id')
            ->first(['exact_text', 'normalized_search_text']);

        if ($arText === null) {
            return null;
        }

        return [
            'id' => 'quran_verse:'.$verseId.':ar',
            'entity_type' => 'quran_verse',
            'entity_id' => $verseId,
            'public_id' => (string) $verse->public_id,
            'locale' => 'ar',
            'title' => $exactRef,
            'body' => (string) $arText->exact_text,
            'normalized_body' => (string) $arText->normalized_search_text,
            'exact_number' => $exactRef,
            'surah_number' => (int) $verse->surah_number,
            'verse_number' => (int) $verse->verse_number,
            'topic_ids' => array_values($topicIds),
            'content_locales' => ['ar'],
            'popularity_score' => 100,
            'updated_at_ts' => time(),
        ];
    }
}
