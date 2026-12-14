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

class GradingMapper implements ImportStepMapper
{
    public function stepCode(): string
    {
        return 'gradings';
    }

    public function sourceTable(): string
    {
        return 'hadiths';
    }

    public function dependencies(): array
    {
        return ['hadiths'];
    }

    public function fetchChunk(SQLite3 $db, ?string $afterSourceKey, int $limit): array
    {
        $afterId = $afterSourceKey !== null ? (int) $afterSourceKey : 0;
        $stmt = $db->prepare(
            'SELECT id, matn_no, matn, type_no, type
             FROM hadiths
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
                    'matn_no' => $r['matn_no'] !== null ? (int) $r['matn_no'] : null,
                    'matn' => $r['matn'] !== null ? trim((string) $r['matn']) : null,
                    'type_no' => $r['type_no'] !== null ? (int) $r['type_no'] : null,
                    'type' => $r['type'] !== null ? trim((string) $r['type']) : null,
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

        /** @var array<string, int> $gradeTermIds */
        $gradeTermIds = [];
        foreach ($conn->table('grade_terms')->get(['id', 'code']) as $t) {
            $gradeTermIds[(string) $t->code] = (int) $t->id;
        }

        /** @var array<string, int> $classificationTermIds */
        $classificationTermIds = [];
        foreach ($conn->table('classification_terms')->get(['id', 'axis', 'code']) as $t) {
            $classificationTermIds[(string) $t->axis.':'.(string) $t->code] = (int) $t->id;
        }

        $externalIds = array_column($rows, 'source_key');
        $pgArr = $this->toPgTextArray($externalIds);

        /** @var array<string, int> $narrationMap */
        $narrationMap = [];
        foreach ($conn->select(
            'SELECT external_id, target_id FROM import_mappings WHERE source_id = ? AND source_table = ? AND target_type = ? AND external_id = ANY(?)',
            [$context->sourceId, 'hadiths', 'narration', $pgArr]
        ) as $m) {
            $narrationMap[(string) $m->external_id] = (int) $m->target_id;
        }

        /** @var array<string, int> $existingGradingMaps */
        $existingGradingMaps = [];
        foreach ($conn->select(
            'SELECT external_id, target_id FROM import_mappings WHERE source_id = ? AND source_table = ? AND target_type = ? AND external_id = ANY(?)',
            [$context->sourceId, 'hadiths_grading', 'hadith_grading', $pgArr]
        ) as $m) {
            $existingGradingMaps[(string) $m->external_id] = (int) $m->target_id;
        }

        /** @var array<string, int> $existingClassificationMaps */
        $existingClassificationMaps = [];
        foreach ($conn->select(
            'SELECT external_id, target_id FROM import_mappings WHERE source_id = ? AND source_table = ? AND target_type = ? AND external_id = ANY(?)',
            [$context->sourceId, 'hadiths_classification', 'hadith_classification', $pgArr]
        ) as $m) {
            $existingClassificationMaps[(string) $m->external_id] = (int) $m->target_id;
        }

        foreach ($rows as $row) {
            $extId = $row['source_key'];
            $payload = $row['payload'];
            $rawRecordId = $row['raw_record_id'];
            $narrationId = $narrationMap[$extId] ?? null;

            if ($narrationId === null) {
                $result->addQuarantine(
                    $rawRecordId,
                    QuarantineService::CATEGORY_INVALID_REQUIRED,
                    'narration_mapping_missing',
                    ['hadith_external_id' => $extId]
                );

                continue;
            }

            $matnLabel = isset($payload['matn']) && is_string($payload['matn']) ? trim($payload['matn']) : '';
            $typeLabel = isset($payload['type']) && is_string($payload['type']) ? trim($payload['type']) : '';
            $didWrite = false;
            $didSkip = false;

            // 1. Hadith grading (missing = unknown, NEVER fabricate daif — §4.1.1 / §4.4).
            if ($matnLabel === '') {
                $result->missingOptional++;
            } else {
                $gradeCode = self::normalizeGradeCode($matnLabel);
                $gradeTermId = $gradeTermIds[$gradeCode] ?? $gradeTermIds['other'];

                if (isset($existingGradingMaps[$extId])) {
                    $didSkip = true;
                } else {
                    $gradingId = (int) $conn->table('hadith_gradings')->insertGetId([
                        'hadith_id' => null,
                        'narration_id' => $narrationId,
                        'hadith_text_id' => null,
                        'scholar_id' => null,
                        'grade_term_id' => $gradeTermId,
                        'original_statement' => $matnLabel,
                        'reasoning' => null,
                        'citation_id' => null,
                        'raw_record_id' => $rawRecordId,
                        'review_state' => 'imported_unverified_citation',
                    ]);

                    $conn->table('import_mappings')->insert([
                        'source_id' => $context->sourceId,
                        'source_table' => 'hadiths_grading',
                        'external_id' => $extId,
                        'target_type' => 'hadith_grading',
                        'target_id' => $gradingId,
                        'raw_record_id' => $rawRecordId,
                    ]);
                    $didWrite = true;
                }
            }

            // 2. Hadith classification (hadiths.type -> attribution / qudsi).
            if ($typeLabel === '') {
                $result->missingOptional++;
            } else {
                $classKey = self::normalizeClassificationKey($typeLabel);
                if ($classKey !== null && isset($classificationTermIds[$classKey])) {
                    if (isset($existingClassificationMaps[$extId])) {
                        $didSkip = true;
                    } else {
                        $classId = (int) $conn->table('hadith_classifications')->insertGetId([
                            'hadith_id' => null,
                            'narration_id' => $narrationId,
                            'hadith_text_id' => null,
                            'term_id' => $classificationTermIds[$classKey],
                            'citation_id' => null,
                            'scholar_id' => null,
                            'raw_record_id' => $rawRecordId,
                            'review_state' => 'imported_unverified_citation',
                        ]);

                        $conn->table('import_mappings')->insert([
                            'source_id' => $context->sourceId,
                            'source_table' => 'hadiths_classification',
                            'external_id' => $extId,
                            'target_type' => 'hadith_classification',
                            'target_id' => $classId,
                            'raw_record_id' => $rawRecordId,
                        ]);
                        $didWrite = true;
                    }
                }
            }

            if ($didWrite) {
                $result->inserted++;
            } elseif ($didSkip) {
                $result->unchanged++;
            }
        }

        return $result;
    }

    public static function normalizeGradeCode(string $raw): string
    {
        $normalized = trim(preg_replace('/\s+/u', ' ', $raw) ?? $raw);

        return match (true) {
            str_contains($normalized, 'صحيح لذاته') => 'sahih_li_zatihi',
            str_contains($normalized, 'صحيح لغيره') => 'sahih_li_gayrihi',
            str_contains($normalized, 'حسن صحيح') => 'hasen_sahih',
            str_contains($normalized, 'حسن لذاته') => 'hasen_li_zatihi',
            str_contains($normalized, 'حسن لغيره') => 'hasen_li_gayrihi',
            $normalized === 'صحيح' || str_contains($normalized, 'إسناده صحيح') => 'sahih',
            $normalized === 'حسن' || str_contains($normalized, 'إسناده حسن') => 'hasen',
            str_contains($normalized, 'شديد الضعف') || str_contains($normalized, 'ضعيف جدا') || str_contains($normalized, 'ضعيف جداً') => 'daif_jiddan',
            $normalized === 'ضعيف' || str_contains($normalized, 'إسناده ضعيف') => 'daif',
            str_contains($normalized, 'موضوع') => 'mawdu',
            default => 'other',
        };
    }

    public static function normalizeClassificationKey(string $raw): ?string
    {
        $normalized = trim(preg_replace('/\s+/u', ' ', $raw) ?? $raw);

        return match (true) {
            str_contains($normalized, 'مرفوع') => 'attribution:marfu',
            str_contains($normalized, 'موقوف') => 'attribution:mawquf',
            str_contains($normalized, 'مقطوع') => 'attribution:maqtu',
            str_contains($normalized, 'قدسي') => 'qudsi:qudsi',
            str_contains($normalized, 'متواتر') => 'transmission_volume:mutawatir',
            str_contains($normalized, 'آحاد') => 'transmission_volume:ahad',
            default => null,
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
