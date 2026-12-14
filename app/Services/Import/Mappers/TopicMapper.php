<?php

declare(strict_types=1);

namespace App\Services\Import\Mappers;

use App\Services\Import\Contracts\ImportStepMapper;
use App\Services\Import\QuarantineService;
use App\Services\Import\StepContext;
use App\Services\Import\StepResult;
use App\Services\Import\TopicCycleGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SQLite3;

class TopicMapper implements ImportStepMapper
{
    public function __construct(
        private readonly TopicCycleGuard $cycleGuard = new TopicCycleGuard,
    ) {}

    public function stepCode(): string
    {
        return 'topics';
    }

    public function sourceTable(): string
    {
        return 'topics';
    }

    public function dependencies(): array
    {
        return ['meaning_groups'];
    }

    public function fetchChunk(SQLite3 $db, ?string $afterSourceKey, int $limit): array
    {
        $afterId = $afterSourceKey !== null ? (int) $afterSourceKey : 0;
        $stmt = $db->prepare(
            'SELECT id, name, parent_id, level, lft, rgt, tree_id, group_id
             FROM topics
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
                    'name' => $r['name'] !== null ? trim((string) $r['name']) : '',
                    'parent_id' => $r['parent_id'] !== null ? (string) $r['parent_id'] : null,
                    'level' => $r['level'] !== null ? (int) $r['level'] : null,
                    'lft' => $r['lft'] !== null ? (int) $r['lft'] : null,
                    'rgt' => $r['rgt'] !== null ? (int) $r['rgt'] : null,
                    'tree_id' => $r['tree_id'] !== null ? (int) $r['tree_id'] : null,
                    'group_id' => $r['group_id'] !== null ? (string) $r['group_id'] : null,
                ],
            ];
        }

        return $rows;
    }

    public function processChunk(StepContext $context, array $rows): StepResult
    {
        $result = new StepResult;
        $conn = DB::connection('pgsql_direct');

        $arLocaleId = (int) $conn->table('locales')->where('code', 'ar')->value('id');
        if ($arLocaleId === 0) {
            $arLocaleId = (int) $conn->table('locales')->insertGetId([
                'code' => 'ar',
                'name' => 'Arabic',
                'direction' => 'rtl',
                'enabled' => true,
            ]);
        }

        $externalIds = array_column($rows, 'source_key');
        $parentExtIds = [];
        $groupExtIds = [];
        foreach ($rows as $row) {
            if (is_string($row['payload']['parent_id'] ?? null) && $row['payload']['parent_id'] !== '') {
                $parentExtIds[$row['payload']['parent_id']] = $row['payload']['parent_id'];
            }
            if (is_string($row['payload']['group_id'] ?? null) && $row['payload']['group_id'] !== '') {
                $groupExtIds[$row['payload']['group_id']] = $row['payload']['group_id'];
            }
        }

        $allTopicLookupIds = array_values(array_unique(array_merge($externalIds, array_values($parentExtIds))));

        /** @var array<string, int> $topicMap */
        $topicMap = [];
        foreach ($conn->select(
            'SELECT external_id, target_id FROM import_mappings WHERE source_id = ? AND source_table = ? AND target_type = ? AND external_id = ANY(?)',
            [$context->sourceId, 'topics', 'topic', $this->toPgTextArray($allTopicLookupIds)]
        ) as $m) {
            $topicMap[(string) $m->external_id] = (int) $m->target_id;
        }

        // Pass 1: Insert all topic nodes with parent_id = NULL and known Arabic name only (§4.1.1 / §4.5.1).
        foreach ($rows as $row) {
            $extId = $row['source_key'];
            $payload = $row['payload'];
            $rawRecordId = $row['raw_record_id'];
            $name = is_string($payload['name'] ?? null) ? trim($payload['name']) : '';

            if ($name === '') {
                $result->addQuarantine(
                    $rawRecordId,
                    QuarantineService::CATEGORY_INVALID_REQUIRED,
                    'topic_name_missing',
                    ['topic_external_id' => $extId]
                );

                continue;
            }

            if (isset($topicMap[$extId])) {
                $result->unchanged++;

                continue;
            }

            $topicId = (int) $conn->table('topics')->insertGetId([
                'public_id' => (string) Str::uuid(),
                'parent_id' => null,
                'code' => 'hk-'.$extId,
                'state' => 'active',
            ]);

            $conn->table('topic_translations')->insert([
                'topic_id' => $topicId,
                'locale_id' => $arLocaleId,
                'name' => $name,
                'description' => null,
            ]);

            $conn->table('import_mappings')->insert([
                'source_id' => $context->sourceId,
                'source_table' => 'topics',
                'external_id' => $extId,
                'target_type' => 'topic',
                'target_id' => $topicId,
                'raw_record_id' => $rawRecordId,
            ]);

            $topicMap[$extId] = $topicId;
            $result->inserted++;
        }

        // Pass 2: Link parent_id with cycle guard and orphan detection (§4.5.1).
        foreach ($rows as $row) {
            $extId = $row['source_key'];
            $payload = $row['payload'];
            $rawRecordId = $row['raw_record_id'];

            if (! isset($topicMap[$extId])) {
                continue;
            }

            $parentExtId = is_string($payload['parent_id'] ?? null) && $payload['parent_id'] !== ''
                ? $payload['parent_id']
                : null;

            if ($parentExtId === null) {
                continue;
            }

            $topicId = $topicMap[$extId];
            $parentId = $topicMap[$parentExtId] ?? null;

            if ($parentId === null) {
                $result->addQuarantine(
                    $rawRecordId,
                    QuarantineService::CATEGORY_INVALID_REQUIRED,
                    'topic_orphan_parent',
                    ['topic_external_id' => $extId, 'parent_external_id' => $parentExtId]
                );

                continue;
            }

            if ($this->cycleGuard->wouldCreateCycle($conn, $topicId, $parentId)) {
                $result->addQuarantine(
                    $rawRecordId,
                    QuarantineService::CATEGORY_INVALID_REQUIRED,
                    'topic_cycle_detected',
                    ['topic_external_id' => $extId, 'parent_external_id' => $parentExtId]
                );

                continue;
            }

            $conn->table('topics')
                ->where('id', $topicId)
                ->whereNull('parent_id')
                ->update(['parent_id' => $parentId]);
        }

        // Pass 3: Resolve group_id -> hadith_id and write deduplicated hadith_topics + topic_assignment_evidence.
        if ($groupExtIds !== []) {
            /** @var array<string, int> $groupHadithMap */
            $groupHadithMap = [];
            foreach ($conn->select(
                'SELECT external_id, target_id FROM import_mappings WHERE source_id = ? AND source_table = ? AND target_type = ? AND external_id = ANY(?)',
                [$context->sourceId, 'meaning_groups', 'hadith', $this->toPgTextArray(array_values($groupExtIds))]
            ) as $m) {
                $groupHadithMap[(string) $m->external_id] = (int) $m->target_id;
            }

            foreach ($rows as $row) {
                $extId = $row['source_key'];
                $payload = $row['payload'];
                $rawRecordId = $row['raw_record_id'];
                $groupExtId = is_string($payload['group_id'] ?? null) && $payload['group_id'] !== ''
                    ? $payload['group_id']
                    : null;

                if ($groupExtId === null || ! isset($topicMap[$extId])) {
                    continue;
                }

                $hadithId = $groupHadithMap[$groupExtId] ?? null;
                if ($hadithId === null) {
                    $result->missingOptional++;

                    continue;
                }

                $topicId = $topicMap[$extId];

                $conn->insert(
                    'INSERT INTO hadith_topics (hadith_id, topic_id, review_state) VALUES (?, ?, ?) ON CONFLICT (hadith_id, topic_id) DO NOTHING',
                    [$hadithId, $topicId, 'imported_unverified']
                );

                $evidenceExists = $conn->table('topic_assignment_evidence')
                    ->where('hadith_id', $hadithId)
                    ->where('topic_id', $topicId)
                    ->where('origin', 'dataset_import')
                    ->where('raw_record_id', $rawRecordId)
                    ->exists();

                if (! $evidenceExists) {
                    $conn->table('topic_assignment_evidence')->insert([
                        'hadith_id' => $hadithId,
                        'topic_id' => $topicId,
                        'origin' => 'dataset_import',
                        'author_id' => null,
                        'citation_id' => null,
                        'raw_record_id' => $rawRecordId,
                        'explanation' => null,
                        'review_state' => 'imported_unverified',
                    ]);
                }
            }
        }

        return $result;
    }

    /**
     * @param  list<string>  $values
     */
    private function toPgTextArray(array $values): string
    {
        return '{'.implode(',', array_map(
            static fn (string $v): string => '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $v).'"',
            $values
        )).'}';
    }
}
