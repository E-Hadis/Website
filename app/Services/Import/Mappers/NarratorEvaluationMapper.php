<?php

declare(strict_types=1);

namespace App\Services\Import\Mappers;

use App\Services\Import\Contracts\ImportStepMapper;
use App\Services\Import\QuarantineService;
use App\Services\Import\StepContext;
use App\Services\Import\StepResult;
use Database\Seeders\GradingAndClassificationTermsSeeder;
use Illuminate\Support\Facades\DB;
use SQLite3;

class NarratorEvaluationMapper implements ImportStepMapper
{
    public function stepCode(): string
    {
        return 'evaluations';
    }

    public function sourceTable(): string
    {
        return 'aqwal';
    }

    public function dependencies(): array
    {
        return ['rawis', 'alems'];
    }

    public function fetchChunk(SQLite3 $db, ?string $afterSourceKey, int $limit): array
    {
        $afterId = $afterSourceKey !== null ? (int) $afterSourceKey : 0;
        $stmt = $db->prepare(
            'SELECT id, alem_id, rawi_id, qawl
             FROM aqwal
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
                    'alem_id' => $r['alem_id'] !== null ? (string) $r['alem_id'] : null,
                    'rawi_id' => $r['rawi_id'] !== null ? (string) $r['rawi_id'] : null,
                    'qawl' => $r['qawl'] !== null ? trim((string) $r['qawl']) : null,
                ],
            ];
        }

        return $rows;
    }

    public function processChunk(StepContext $context, array $rows): StepResult
    {
        $result = new StepResult;
        $conn = DB::connection('pgsql_direct');

        GradingAndClassificationTermsSeeder::seedOnConnection('pgsql_direct');

        /** @var array<string, int> $evalTermIds */
        $evalTermIds = [];
        foreach ($conn->table('narrator_evaluation_terms')->get(['id', 'code']) as $t) {
            $evalTermIds[(string) $t->code] = (int) $t->id;
        }

        $externalIds = array_column($rows, 'source_key');
        $rawiIds = [];
        $alemIds = [];
        foreach ($rows as $row) {
            if (is_string($row['payload']['rawi_id'] ?? null) && $row['payload']['rawi_id'] !== '') {
                $rawiIds[$row['payload']['rawi_id']] = $row['payload']['rawi_id'];
            }
            if (is_string($row['payload']['alem_id'] ?? null) && $row['payload']['alem_id'] !== '') {
                $alemIds[$row['payload']['alem_id']] = $row['payload']['alem_id'];
            }
        }

        /** @var array<string, int> $existingMaps */
        $existingMaps = [];
        foreach ($conn->select(
            'SELECT external_id, target_id FROM import_mappings WHERE source_id = ? AND source_table = ? AND target_type = ? AND external_id = ANY(?)',
            [$context->sourceId, 'aqwal', 'narrator_evaluation', $this->toPgTextArray($externalIds)]
        ) as $m) {
            $existingMaps[(string) $m->external_id] = (int) $m->target_id;
        }

        /** @var array<string, int> $rawiPersonMap */
        $rawiPersonMap = [];
        if ($rawiIds !== []) {
            foreach ($conn->select(
                'SELECT external_id, target_id FROM import_mappings WHERE source_id = ? AND source_table = ? AND target_type = ? AND external_id = ANY(?)',
                [$context->sourceId, 'rawis', 'person', $this->toPgTextArray(array_values($rawiIds))]
            ) as $m) {
                $rawiPersonMap[(string) $m->external_id] = (int) $m->target_id;
            }
        }

        /** @var array<string, int> $alemPersonMap */
        $alemPersonMap = [];
        if ($alemIds !== []) {
            foreach ($conn->select(
                'SELECT external_id, target_id FROM import_mappings WHERE source_id = ? AND source_table = ? AND target_type = ? AND external_id = ANY(?)',
                [$context->sourceId, 'alems', 'person', $this->toPgTextArray(array_values($alemIds))]
            ) as $m) {
                $alemPersonMap[(string) $m->external_id] = (int) $m->target_id;
            }
        }

        foreach ($rows as $row) {
            $extId = $row['source_key'];
            $payload = $row['payload'];
            $rawRecordId = $row['raw_record_id'];

            if (isset($existingMaps[$extId])) {
                $result->unchanged++;

                continue;
            }

            $rawiExtId = is_string($payload['rawi_id'] ?? null) ? $payload['rawi_id'] : null;
            $narratorId = $rawiExtId !== null ? ($rawiPersonMap[$rawiExtId] ?? null) : null;

            if ($narratorId === null) {
                $result->addQuarantine(
                    $rawRecordId,
                    QuarantineService::CATEGORY_INVALID_REQUIRED,
                    'narrator_mapping_missing',
                    ['aqwal_id' => $extId, 'rawi_id' => $rawiExtId]
                );

                continue;
            }

            $alemExtId = is_string($payload['alem_id'] ?? null) ? $payload['alem_id'] : null;
            $criticId = $alemExtId !== null ? ($alemPersonMap[$alemExtId] ?? null) : null;
            if ($alemExtId !== null && $criticId === null) {
                $result->unresolvedIdentity++;
            }

            $qawl = is_string($payload['qawl'] ?? null) ? trim($payload['qawl']) : '';
            $termCode = self::normalizeEvaluationTermCode($qawl);
            $termId = $evalTermIds[$termCode] ?? $evalTermIds['other'];

            $evalId = (int) $conn->table('narrator_evaluations')->insertGetId([
                'narrator_id' => $narratorId,
                'critic_id' => $criticId,
                'term_id' => $termId,
                'original_statement' => $qawl !== '' ? $qawl : null,
                'context' => null,
                'citation_id' => null,
                'raw_record_id' => $rawRecordId,
                'review_state' => 'imported_unverified_citation',
            ]);

            $conn->table('import_mappings')->insert([
                'source_id' => $context->sourceId,
                'source_table' => 'aqwal',
                'external_id' => $extId,
                'target_type' => 'narrator_evaluation',
                'target_id' => $evalId,
                'raw_record_id' => $rawRecordId,
            ]);

            $result->inserted++;
        }

        return $result;
    }

    public static function normalizeEvaluationTermCode(string $raw): string
    {
        $normalized = trim(preg_replace('/\s+/u', ' ', $raw) ?? $raw);

        return match (true) {
            $normalized === '' => 'other',
            str_contains($normalized, 'ثقة') => 'thiqah',
            str_contains($normalized, 'صدوق') => 'saduq',
            str_contains($normalized, 'لا بأس به') => 'la_basa_bihi',
            str_contains($normalized, 'ليس بالقوي') => 'laysa_bil_qawi',
            str_contains($normalized, 'مجهول الحال') => 'majhul_hal',
            str_contains($normalized, 'مجهول') => 'majhul',
            str_contains($normalized, 'لا يعرف') => 'la_yuraf',
            str_contains($normalized, 'متروك') => 'matruk',
            str_contains($normalized, 'منكر') => 'munkar',
            str_contains($normalized, 'كذاب') => 'kadhdhab',
            str_contains($normalized, 'ضعيف') || str_contains($normalized, 'ضعفه') || str_contains($normalized, 'الضعفاء') => 'daif',
            default => 'other',
        };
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
