<?php

declare(strict_types=1);

namespace App\Services\ReadModel\Builders;

use App\Models\OutboxEvent;
use App\Services\ReadModel\BuiltProjection;
use App\Services\ReadModel\ProjectionBuilderInterface;
use App\Services\ReadModel\ProjectionTarget;
use Illuminate\Support\Facades\DB;

final class TopicProjectionBuilder implements ProjectionBuilderInterface
{
    public function supports(string $entityType, string $projectionKind): bool
    {
        return $entityType === 'topic' && $projectionKind === 'detail';
    }

    public function resolveTargetsFromOutbox(OutboxEvent $event): array
    {
        $table = (string) ($event->payload['table'] ?? '');
        if (! in_array($table, ['topics', 'topic_translations', 'topic_aliases'], true)) {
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
            $targets[] = new ProjectionTarget('topic', $id, 'global', 'detail');
        }

        return $targets;
    }

    public function build(ProjectionTarget $target): BuiltProjection
    {
        $conn = DB::connection('pgsql_direct');
        $topic = $conn->table('topics')->where('id', $target->entityId)->first();

        if ($topic === null) {
            return BuiltProjection::unpublishable('deleted');
        }

        if ((string) $topic->state !== 'active') {
            return BuiltProjection::unpublishable('state:'.(string) $topic->state);
        }

        $translations = $conn->table('topic_translations as tt')
            ->join('locales as l', 'l.id', '=', 'tt.locale_id')
            ->where('tt.topic_id', $target->entityId)
            ->orderBy('l.code')
            ->get(['l.code as locale', 'tt.name', 'tt.description', 'tt.locale_id']);

        $ancestors = $conn->select(<<<'SQL'
            WITH RECURSIVE anc(id, parent_id, code, depth) AS (
                SELECT t.id, t.parent_id, t.code, 1
                FROM topics t
                WHERE t.id = ?
                UNION ALL
                SELECT p.id, p.parent_id, p.code, a.depth + 1
                FROM topics p
                JOIN anc a ON p.id = a.parent_id
                WHERE a.depth < 128
            )
            SELECT id, code, depth FROM anc WHERE id <> ? ORDER BY depth DESC
        SQL, [$target->entityId, $target->entityId]);

        $hadithCount = $conn->table('hadith_topics')->where('topic_id', $target->entityId)->count();

        $dependencies = [];
        $formattedTranslations = [];
        foreach ($translations as $tr) {
            $dependencies[] = ['source_type' => 'locale', 'source_id' => (int) $tr->locale_id];
            $formattedTranslations[(string) $tr->locale] = [
                'name' => (string) $tr->name,
                'description' => $tr->description !== null ? (string) $tr->description : null,
            ];
        }

        return BuiltProjection::publishable([
            'id' => (int) $topic->id,
            'public_id' => (string) $topic->public_id,
            'code' => (string) $topic->code,
            'parent_id' => $topic->parent_id !== null ? (int) $topic->parent_id : null,
            'ancestors' => array_map(static fn (object $a): array => [
                'id' => (int) $a->id,
                'code' => (string) $a->code,
            ], $ancestors),
            'translations' => $formattedTranslations,
            'hadith_count' => $hadithCount,
        ], $dependencies);
    }
}
