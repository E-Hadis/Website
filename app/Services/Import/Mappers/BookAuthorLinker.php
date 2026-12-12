<?php

declare(strict_types=1);

namespace App\Services\Import\Mappers;

use Illuminate\Support\Facades\DB;

/**
 * Second-pass linker run after TASK-0204 (persons/rawis/alems) import.
 * Links works to verified person IDs ONLY via exact external ID mapping (never by name-only auto-merge).
 */
class BookAuthorLinker
{
    public function linkByExternalAuthorNo(int $sourceId): int
    {
        $conn = DB::connection('pgsql_direct');

        $authorRoleId = $conn->table('contributor_roles')->where('code', 'author')->value('id');
        if (! is_numeric($authorRoleId)) {
            return 0;
        }
        $authorRoleId = (int) $authorRoleId;

        $bookMappings = $conn->select(<<<'SQL'
            SELECT im.target_id AS work_id,
                   rr.raw_json->>'author_no' AS author_no,
                   rr.raw_json->>'author_name' AS author_name
            FROM import_mappings im
            JOIN raw_records rr ON rr.id = im.raw_record_id
            WHERE im.source_id = ?
              AND im.source_table = 'books'
              AND im.target_type = 'work'
              AND rr.raw_json->>'author_no' IS NOT NULL
        SQL, [$sourceId]);

        $linked = 0;
        foreach ($bookMappings as $bm) {
            $authorNo = trim((string) $bm->author_no);
            if ($authorNo === '' || $authorNo === '0') {
                continue;
            }

            // Match strictly by source external_id on alems or rawis (never by fuzzy name).
            $personId = $conn->table('import_mappings')
                ->where('source_id', $sourceId)
                ->whereIn('source_table', ['alems', 'rawis'])
                ->where('external_id', $authorNo)
                ->where('target_type', 'person')
                ->orderByRaw("CASE WHEN source_table = 'alems' THEN 0 ELSE 1 END")
                ->value('target_id');

            if (! is_numeric($personId)) {
                continue;
            }

            $inserted = $conn->table('work_authors')->insertOrIgnore([
                'work_id' => (int) $bm->work_id,
                'person_id' => (int) $personId,
                'role_id' => $authorRoleId,
                'citation_id' => null,
                'credit_order' => 1,
                'credited_name' => is_string($bm->author_name) && trim($bm->author_name) !== '' ? trim($bm->author_name) : null,
                'review_state' => 'pending_review',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if ($inserted > 0) {
                $linked++;
            }
        }

        return $linked;
    }
}
