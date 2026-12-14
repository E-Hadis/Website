<?php

declare(strict_types=1);

namespace App\Services\ReadModel\Builders;

use App\Models\OutboxEvent;
use App\Services\ReadModel\BuiltProjection;
use App\Services\ReadModel\ProjectionBuilderInterface;
use App\Services\ReadModel\ProjectionTarget;
use Illuminate\Support\Facades\DB;

final class SharedTopicCandidateBuilder implements ProjectionBuilderInterface
{
    public const MAX_CANDIDATES_PER_BUCKET = 20;

    public function supports(string $entityType, string $projectionKind): bool
    {
        return $entityType === 'topic' && $projectionKind === 'posting';
    }

    public function resolveTargetsFromOutbox(OutboxEvent $event): array
    {
        $table = (string) ($event->payload['table'] ?? '');
        if (! in_array($table, ['verse_topics', 'surah_topics', 'work_topics', 'hadith_topics'], true)) {
            return [];
        }

        $topicIds = [];
        $rawIds = $event->payload['entity_ids'] ?? [$event->aggregate_id];
        if (is_array($rawIds)) {
            foreach ($rawIds as $val) {
                if (is_numeric($val)) {
                    $topicIds[(int) $val] = (int) $val;
                }
            }
        }

        $targets = [];
        foreach ($topicIds as $id) {
            $targets[] = new ProjectionTarget('topic', $id, 'global', 'posting');
        }

        return $targets;
    }

    public function build(ProjectionTarget $target): BuiltProjection
    {
        $conn = DB::connection('pgsql_direct');
        $topic = $conn->table('topics')->where('id', $target->entityId)->first(['id', 'code', 'state']);
        if ($topic === null || (string) $topic->state !== 'active') {
            return BuiltProjection::unpublishable('inactive_or_deleted');
        }

        // Bounded posting list — NEVER creates N^2 canonical DB relation rows (§4.5.0).
        $verseIds = $conn->table('verse_topics')
            ->where('topic_id', $target->entityId)
            ->orderBy('verse_id')
            ->limit(self::MAX_CANDIDATES_PER_BUCKET)
            ->pluck('verse_id')
            ->map(static fn (mixed $v): int => (int) $v)
            ->all();

        $surahIds = $conn->table('surah_topics')
            ->where('topic_id', $target->entityId)
            ->orderBy('surah_id')
            ->limit(self::MAX_CANDIDATES_PER_BUCKET)
            ->pluck('surah_id')
            ->map(static fn (mixed $v): int => (int) $v)
            ->all();

        $hadithIds = $conn->table('hadith_topics')
            ->where('topic_id', $target->entityId)
            ->orderBy('hadith_id')
            ->limit(self::MAX_CANDIDATES_PER_BUCKET)
            ->pluck('hadith_id')
            ->map(static fn (mixed $v): int => (int) $v)
            ->all();

        $workIds = $conn->table('work_topics')
            ->where('topic_id', $target->entityId)
            ->orderBy('work_id')
            ->limit(self::MAX_CANDIDATES_PER_BUCKET)
            ->pluck('work_id')
            ->map(static fn (mixed $v): int => (int) $v)
            ->all();

        return BuiltProjection::publishable([
            'topic_id' => (int) $topic->id,
            'code' => (string) $topic->code,
            'candidate_label' => 'shared_topic_suggestion',
            'max_per_bucket' => self::MAX_CANDIDATES_PER_BUCKET,
            'verse_ids' => $verseIds,
            'surah_ids' => $surahIds,
            'hadith_ids' => $hadithIds,
            'work_ids' => $workIds,
        ], [
            ['source_type' => 'topic', 'source_id' => (int) $topic->id],
        ]);
    }
}
