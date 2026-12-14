<?php

declare(strict_types=1);

namespace App\Services\Import\Mappers;

use App\Services\Import\Contracts\ImportStepMapper;
use App\Services\Import\QuarantineService;
use App\Services\Import\StepContext;
use App\Services\Import\StepResult;
use App\Support\GlobalHadithNumberGenerator;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SQLite3;

class MeaningGroupMapper implements ImportStepMapper
{
    public function stepCode(): string
    {
        return 'meaning_groups';
    }

    public function sourceTable(): string
    {
        return 'meaning_groups';
    }

    public function dependencies(): array
    {
        return ['hadiths'];
    }

    public function fetchChunk(SQLite3 $db, ?string $afterSourceKey, int $limit): array
    {
        $afterId = $afterSourceKey !== null ? (int) $afterSourceKey : 0;
        $stmt = $db->prepare(
            'SELECT id, taraf_id, is_qudsi, matn_no, sahaba_qty, repeat_qty, nass
             FROM meaning_groups
             WHERE id > :after
             ORDER BY id ASC
             LIMIT :limit'
        );

        if ($stmt === false) {
            return [];
        }

        $stmt->bindValue(':after', $afterId, SQLITE3_INTEGER);
        $stmt->bindValue(':limit', $limit, SQLITE3_INTEGER);
        $res = $stmt->execute();
        if ($res === false) {
            return [];
        }

        $rows = [];
        while (($r = $res->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = [
                'source_key' => (string) $r['id'],
                'payload' => [
                    'id' => (int) $r['id'],
                    'taraf_id' => $r['taraf_id'] !== null ? (int) $r['taraf_id'] : null,
                    'is_qudsi' => (int) ($r['is_qudsi'] ?? 0),
                    'matn_no' => $r['matn_no'] !== null ? (int) $r['matn_no'] : null,
                    'sahaba_qty' => (int) ($r['sahaba_qty'] ?? 0),
                    'repeat_qty' => (int) ($r['repeat_qty'] ?? 0),
                    'nass' => $r['nass'],
                ],
            ];
        }

        return $rows;
    }

    public function processChunk(StepContext $context, array $rows): StepResult
    {
        $result = new StepResult;
        $conn = DB::connection('pgsql_direct');
        $externalIds = array_column($rows, 'source_key');

        /** @var array<string, int> $existingGroups */
        $existingGroups = [];
        foreach ($conn->select(
            'SELECT external_id, target_id FROM import_mappings WHERE source_id = ? AND source_table = ? AND target_type = ? AND external_id = ANY(?)',
            [$context->sourceId, 'meaning_groups', 'hadith', '{'.implode(',', array_map(static fn (string $v): string => '"'.str_replace('"', '\\"', $v).'"', $externalIds)).'}']
        ) as $m) {
            $existingGroups[(string) $m->external_id] = (int) $m->target_id;
        }

        // Resolve member narrations for all group_ids in this chunk in one set-based query.
        $groupIdList = array_map(static fn (string $id): string => '"'.str_replace('"', '\\"', $id).'"', $externalIds);
        $pgArr = '{'.implode(',', $groupIdList).'}';

        /** @var array<string, list<int>> $groupToNarrations */
        $groupToNarrations = [];
        foreach ($conn->select(<<<'SQL'
            SELECT rr.raw_json->>'group_id' AS group_id, im.target_id AS narration_id
            FROM import_mappings im
            JOIN raw_records rr ON rr.id = im.raw_record_id
            WHERE im.source_id = ?
              AND im.source_table = 'hadiths'
              AND im.target_type = 'narration'
              AND rr.raw_json->>'group_id' = ANY(?)
            ORDER BY im.target_id ASC
        SQL, [$context->sourceId, $pgArr]) as $memberRow) {
            $gid = (string) $memberRow->group_id;
            $groupToNarrations[$gid][] = (int) $memberRow->narration_id;
        }

        foreach ($rows as $row) {
            $payload = $row['payload'];
            $groupKey = $row['source_key'];
            $memberNarrationIds = $groupToNarrations[$groupKey] ?? [];
            $declaredRepeat = (int) ($payload['repeat_qty'] ?? 0);

            if ($memberNarrationIds === []) {
                if ($declaredRepeat > 0) {
                    // Orphan group whose narrations could not be resolved -> quarantine (§2.1).
                    $result->addQuarantine(
                        $row['raw_record_id'],
                        QuarantineService::CATEGORY_INVALID_REQUIRED,
                        'orphan_meaning_group',
                        ['group_id' => $groupKey, 'declared_repeat_qty' => $declaredRepeat]
                    );
                } else {
                    // Empty group with 0 members -> report without fabricating fake members (§8).
                    $result->missingOptional++;
                }

                continue;
            }

            if (isset($existingGroups[$groupKey])) {
                $hadithId = $existingGroups[$groupKey];
                $added = $this->syncCandidateMembersAndRelations($conn, $hadithId, $memberNarrationIds, $groupKey, $payload['taraf_id'] ?? null, $row['raw_record_id']);
                if ($added > 0) {
                    $result->updated++;
                } else {
                    $result->unchanged++;
                }

                continue;
            }

            $now = now();
            // Pick preferred_text_id from first member's primary_matn (or combined) if available.
            $preferredTextId = $conn->table('narration_texts')
                ->where('narration_id', $memberNarrationIds[0])
                ->orderByRaw("CASE WHEN role = 'primary_matn' THEN 0 ELSE 1 END")
                ->value('text_id');

            $hadithId = (int) $conn->table('hadiths')->insertGetId([
                'public_id' => (string) Str::uuid(),
                'global_number' => GlobalHadithNumberGenerator::next('pgsql_direct'),
                'preferred_text_id' => is_numeric($preferredTextId) ? (int) $preferredTextId : null,
                'state' => 'published',
                'completeness' => 'candidate_group',
                'revision' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->syncCandidateMembersAndRelations($conn, $hadithId, $memberNarrationIds, $groupKey, $payload['taraf_id'] ?? null, $row['raw_record_id']);

            $conn->table('import_mappings')->insert([
                'source_id' => $context->sourceId,
                'source_table' => 'meaning_groups',
                'external_id' => $groupKey,
                'target_type' => 'hadith',
                'target_id' => $hadithId,
                'raw_record_id' => $row['raw_record_id'],
                'identity_state' => 'candidate',
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $result->inserted++;
        }

        return $result;
    }

    /**
     * @param  list<int>  $memberNarrationIds
     */
    private function syncCandidateMembersAndRelations(
        Connection $conn,
        int $hadithId,
        array $memberNarrationIds,
        string $groupKey,
        mixed $tarafId,
        int $rawRecordId,
    ): int {
        $now = now();
        $provenance = json_encode([
            'origin' => 'hadith-kg',
            'meaning_group_id' => $groupKey,
            'taraf_id' => is_numeric($tarafId) ? (int) $tarafId : null,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $added = 0;
        foreach ($memberNarrationIds as $narrationId) {
            $inserted = $conn->table('hadith_group_members')->insertOrIgnore([
                'hadith_id' => $hadithId,
                'narration_id' => $narrationId,
                'relation_type' => 'candidate_member',
                'evidence' => "hadith-kg meaning_group #{$groupKey}",
                'review_state' => 'candidate',
                'provenance' => $provenance,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $added += $inserted;
        }

        // Link anchor narration to sibling narrations as meaning_group_candidate (linear, avoids N^2 explosion).
        $anchorId = $memberNarrationIds[0];
        $memberCount = count($memberNarrationIds);
        for ($i = 1; $i < $memberCount; $i++) {
            $siblingId = $memberNarrationIds[$i];
            if ($anchorId === $siblingId) {
                continue;
            }

            $conn->table('narration_relations')->insertOrIgnore([
                'from_narration_id' => $anchorId,
                'to_narration_id' => $siblingId,
                'relation_type' => 'meaning_group_candidate',
                'evidence' => "hadith-kg meaning_group #{$groupKey}",
                'raw_record_id' => $rawRecordId,
                'review_state' => 'candidate',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        return $added;
    }
}
