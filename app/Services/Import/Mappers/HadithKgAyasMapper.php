<?php

declare(strict_types=1);

namespace App\Services\Import\Mappers;

use App\Services\Import\Contracts\ImportStepMapper;
use App\Services\Import\QuarantineService;
use App\Services\Import\StepContext;
use App\Services\Import\StepResult;
use App\Services\Quran\ArabicTextNormalizer;
use App\Services\Relations\ScriptureRelationService;
use Illuminate\Support\Facades\DB;
use SQLite3;

class HadithKgAyasMapper implements ImportStepMapper
{
    public function __construct(
        private readonly ArabicTextNormalizer $normalizer = new ArabicTextNormalizer,
        private readonly ScriptureRelationService $relations = new ScriptureRelationService,
    ) {}

    public function stepCode(): string
    {
        return 'hadith_ayas';
    }

    public function sourceTable(): string
    {
        return 'hadith_ayas';
    }

    public function dependencies(): array
    {
        return ['hadiths'];
    }

    public function fetchChunk(SQLite3 $db, ?string $afterSourceKey, int $limit): array
    {
        if (! $db->querySingle("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'hadith_ayas'")) {
            return [];
        }

        $afterHadithId = 0;
        $afterSeq = -1;
        if ($afterSourceKey !== null && str_contains($afterSourceKey, ':')) {
            [$h, $s] = explode(':', $afterSourceKey, 2);
            $afterHadithId = (int) $h;
            $afterSeq = (int) $s;
        }

        $stmt = $db->prepare(
            'SELECT ha.hadith_id, ha.seq, ha.start, ha."end", h.nass
             FROM hadith_ayas ha
             JOIN hadiths h ON h.id = ha.hadith_id
             WHERE (ha.hadith_id > :after_h) OR (ha.hadith_id = :after_h2 AND ha.seq > :after_s)
             ORDER BY ha.hadith_id ASC, ha.seq ASC
             LIMIT :limit'
        );

        if ($stmt === false) {
            return [];
        }

        $stmt->bindValue(':after_h', $afterHadithId, SQLITE3_INTEGER);
        $stmt->bindValue(':after_h2', $afterHadithId, SQLITE3_INTEGER);
        $stmt->bindValue(':after_s', $afterSeq, SQLITE3_INTEGER);
        $stmt->bindValue(':limit', $limit, SQLITE3_INTEGER);
        $res = $stmt->execute();
        if ($res === false) {
            return [];
        }

        $rows = [];
        while (($r = $res->fetchArray(SQLITE3_ASSOC)) !== false) {
            $hid = (int) $r['hadith_id'];
            $seq = (int) $r['seq'];
            $start = (int) $r['start'];
            $end = (int) $r['end'];
            $nass = is_string($r['nass']) ? $r['nass'] : '';
            $excerpt = ($start >= 0 && $end > $start && $end <= mb_strlen($nass, 'UTF-8'))
                ? mb_substr($nass, $start, $end - $start, 'UTF-8')
                : null;

            $rows[] = [
                'source_key' => $hid.':'.$seq,
                'payload' => [
                    'hadith_id' => (string) $hid,
                    'seq' => $seq,
                    'start' => $start,
                    'end' => $end,
                    'excerpt' => $excerpt,
                ],
            ];
        }

        return $rows;
    }

    public function processChunk(StepContext $context, array $rows): StepResult
    {
        $result = new StepResult;
        $conn = DB::connection('pgsql_direct');

        $hadithExtIds = [];
        foreach ($rows as $row) {
            if (is_string($row['payload']['hadith_id'] ?? null)) {
                $hadithExtIds[$row['payload']['hadith_id']] = $row['payload']['hadith_id'];
            }
        }

        /** @var array<string, int> $narrationMap */
        $narrationMap = [];
        if ($hadithExtIds !== []) {
            $pgArr = '{'.implode(',', array_map(
                static fn (string $v): string => '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $v).'"',
                array_values($hadithExtIds)
            )).'}';

            foreach ($conn->select(
                'SELECT external_id, target_id FROM import_mappings WHERE source_id = ? AND source_table = ? AND target_type = ? AND external_id = ANY(?)',
                [$context->sourceId, 'hadiths', 'narration', $pgArr]
            ) as $m) {
                $narrationMap[(string) $m->external_id] = (int) $m->target_id;
            }
        }

        foreach ($rows as $row) {
            $payload = $row['payload'];
            $rawRecordId = $row['raw_record_id'];
            $hadithExtId = (string) ($payload['hadith_id'] ?? '');
            $narrationId = $narrationMap[$hadithExtId] ?? null;

            if ($narrationId === null) {
                $result->addQuarantine(
                    $rawRecordId,
                    QuarantineService::CATEGORY_INVALID_REQUIRED,
                    'hadith_aya_narration_missing',
                    ['source_key' => $row['source_key']]
                );

                continue;
            }

            $excerpt = is_string($payload['excerpt'] ?? null) ? trim($payload['excerpt']) : '';
            if ($excerpt === '') {
                $result->addQuarantine(
                    $rawRecordId,
                    QuarantineService::CATEGORY_INVALID_REQUIRED,
                    'hadith_aya_invalid_offset',
                    ['source_key' => $row['source_key']]
                );

                continue;
            }

            $normalized = $this->normalizer->normalizeForSearch($excerpt);
            $matchedVerseId = $conn->table('quran_verse_texts')
                ->where('normalized_search_text', $normalized)
                ->value('verse_id');

            if ($matchedVerseId === null) {
                $result->missingOptional++;

                continue;
            }

            // §4.5.0: Hadith-KG hadith_ayas MUST ONLY be imported as draft/unverified quotes_verse candidates!
            $this->relations->attachToVerses(
                hadithId: null,
                narrationId: $narrationId,
                verseIds: [(int) $matchedVerseId],
                typeCode: 'quotes_verse',
                evidence: [
                    'raw_record_id' => $rawRecordId,
                    'origin' => 'dataset_import',
                    'original_statement' => $excerpt,
                    'explanation' => 'Hadith-KG hadith_ayas offset candidate (unverified).',
                    'review_state' => 'draft',
                ],
            );

            $result->inserted++;
        }

        return $result;
    }
}
