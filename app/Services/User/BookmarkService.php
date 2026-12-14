<?php

declare(strict_types=1);

namespace App\Services\User;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Private user bookmarks service (TASK-0706).
 * Strictly isolated per user_id; never shared across users or cached publicly.
 */
final class BookmarkService
{
    /** @var list<string> */
    private const ALLOWED_ENTITY_TYPES = ['quran_surah', 'quran_verse', 'hadith', 'person', 'work', 'topic'];

    /**
     * @return list<array<string, mixed>>
     */
    public function listForUser(int $userId, ?string $folder = null): array
    {
        $query = DB::connection('pgsql_direct')
            ->table('user_bookmarks')
            ->where('user_id', $userId)
            ->orderByDesc('updated_at');

        if ($folder !== null && $folder !== '') {
            $query->where('folder', $folder);
        }

        $out = [];
        foreach ($query->get() as $row) {
            $out[] = [
                'id' => (int) $row->id,
                'entity_type' => (string) $row->entity_type,
                'entity_id' => (int) $row->entity_id,
                'folder' => (string) $row->folder,
                'note' => $row->note,
            ];
        }

        return $out;
    }

    public function upsert(int $userId, string $entityType, int $entityId, string $folder = 'default', ?string $note = null): int
    {
        if (! in_array($entityType, self::ALLOWED_ENTITY_TYPES, true)) {
            throw new InvalidArgumentException("Unsupported bookmark entity_type [{$entityType}].");
        }
        if ($entityId < 1) {
            throw new InvalidArgumentException('entity_id must be a positive integer.');
        }

        $conn = DB::connection('pgsql_direct');
        $existing = $conn->table('user_bookmarks')
            ->where('user_id', $userId)
            ->where('entity_type', $entityType)
            ->where('entity_id', $entityId)
            ->value('id');

        if ($existing !== null) {
            $conn->table('user_bookmarks')->where('id', (int) $existing)->update([
                'folder' => trim($folder) ?: 'default',
                'note' => $note,
                'updated_at' => now(),
            ]);

            return (int) $existing;
        }

        return (int) $conn->table('user_bookmarks')->insertGetId([
            'user_id' => $userId,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'folder' => trim($folder) ?: 'default',
            'note' => $note,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Delete bookmark ONLY if it belongs to $userId; returns false if missing or owned by another user.
     */
    public function deleteForUser(int $userId, int $bookmarkId): bool
    {
        $deleted = DB::connection('pgsql_direct')
            ->table('user_bookmarks')
            ->where('id', $bookmarkId)
            ->where('user_id', $userId)
            ->delete();

        return $deleted > 0;
    }
}
