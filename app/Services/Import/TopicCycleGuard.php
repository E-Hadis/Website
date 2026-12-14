<?php

declare(strict_types=1);

namespace App\Services\Import;

use Illuminate\Database\Connection;

final class TopicCycleGuard
{
    public const MAX_DEPTH = 128;

    /**
     * Check whether assigning $parentId to $topicId would form a cycle in the topics hierarchy.
     */
    public function wouldCreateCycle(Connection $conn, int $topicId, int $parentId): bool
    {
        if ($topicId === $parentId) {
            return true;
        }

        $row = $conn->selectOne(<<<'SQL'
            WITH RECURSIVE ancestors(id, parent_id, depth) AS (
                SELECT id, parent_id, 1
                FROM topics
                WHERE id = ?
                UNION ALL
                SELECT t.id, t.parent_id, a.depth + 1
                FROM topics t
                JOIN ancestors a ON t.id = a.parent_id
                WHERE a.depth < ?
            )
            SELECT EXISTS(SELECT 1 FROM ancestors WHERE id = ?) AS has_cycle
        SQL, [$parentId, self::MAX_DEPTH, $topicId]);

        return $row !== null && (bool) $row->has_cycle;
    }
}
