<?php

declare(strict_types=1);

namespace App\Services\Import\Mappers;

use App\Services\Import\Contracts\ImportStepMapper;
use App\Services\Import\QuarantineService;
use App\Services\Import\StepContext;
use App\Services\Import\StepResult;
use App\Support\NameNormalizer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SQLite3;

class HadithNarrationMapper implements ImportStepMapper
{
    public function stepCode(): string
    {
        return 'hadiths';
    }

    public function sourceTable(): string
    {
        return 'hadiths';
    }

    public function dependencies(): array
    {
        return ['books'];
    }

    public function fetchChunk(SQLite3 $db, ?string $afterSourceKey, int $limit): array
    {
        $afterId = $afterSourceKey !== null ? (int) $afterSourceKey : 0;
        $stmt = $db->prepare(
            'SELECT id, book_id, no_inbook, page_no, type_no, type, matn_no, matn, group_id, takhrij, taraf_nass, nass, matn_start, matn_end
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
                    'book_id' => $r['book_id'] !== null ? (int) $r['book_id'] : null,
                    'no_inbook' => $r['no_inbook'] !== null ? (string) $r['no_inbook'] : null,
                    'page_no' => $r['page_no'] !== null ? (string) $r['page_no'] : null,
                    'type_no' => $r['type_no'] !== null ? (int) $r['type_no'] : null,
                    'type' => $r['type'],
                    'matn_no' => $r['matn_no'] !== null ? (int) $r['matn_no'] : null,
                    'matn' => $r['matn'],
                    'group_id' => $r['group_id'] !== null ? (int) $r['group_id'] : null,
                    'takhrij' => $r['takhrij'] !== null ? (int) $r['takhrij'] : null,
                    'taraf_nass' => $r['taraf_nass'],
                    'nass' => $r['nass'],
                    'matn_start' => $r['matn_start'] !== null ? (int) $r['matn_start'] : null,
                    'matn_end' => $r['matn_end'] !== null ? (int) $r['matn_end'] : null,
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

        /** @var array<string, int> $existingNarrations */
        $existingNarrations = [];
        foreach ($conn->select(
            'SELECT external_id, target_id FROM import_mappings WHERE source_id = ? AND source_table = ? AND target_type = ? AND external_id = ANY(?)',
            [$context->sourceId, 'hadiths', 'narration', '{'.implode(',', array_map(static fn (string $v): string => '"'.str_replace('"', '\\"', $v).'"', $externalIds)).'}']
        ) as $m) {
            $existingNarrations[(string) $m->external_id] = (int) $m->target_id;
        }

        // Preload book_id -> work_id & numbering_scheme_id maps.
        $bookExtIds = [];
        foreach ($rows as $row) {
            if (isset($row['payload']['book_id']) && is_numeric($row['payload']['book_id'])) {
                $bookExtIds[(string) $row['payload']['book_id']] = (string) $row['payload']['book_id'];
            }
        }

        /** @var array<string, int> $bookToWork */
        $bookToWork = [];
        /** @var array<int, int> $workToScheme */
        $workToScheme = [];

        if ($bookExtIds !== []) {
            $pgArr = '{'.implode(',', array_map(static fn (string $v): string => '"'.str_replace('"', '\\"', $v).'"', array_values($bookExtIds))).'}';
            foreach ($conn->select(
                'SELECT external_id, target_id FROM import_mappings WHERE source_id = ? AND source_table = ? AND target_type = ? AND external_id = ANY(?)',
                [$context->sourceId, 'books', 'work', $pgArr]
            ) as $bm) {
                $bookToWork[(string) $bm->external_id] = (int) $bm->target_id;
            }

            if ($bookToWork !== []) {
                $workIds = array_values(array_unique(array_values($bookToWork)));
                foreach ($conn->table('numbering_schemes')->whereIn('work_id', $workIds)->get(['id', 'work_id']) as $ns) {
                    $workToScheme[(int) $ns->work_id] = (int) $ns->id;
                }
            }
        }

        $arLocaleId = $conn->table('locales')->where('code', 'ar')->value('id');
        $arLocaleId = is_numeric($arLocaleId) ? (int) $arLocaleId : null;

        foreach ($rows as $row) {
            $payload = $row['payload'];
            $nass = is_string($payload['nass'] ?? null) ? trim($payload['nass']) : '';
            $bookExtKey = isset($payload['book_id']) && is_numeric($payload['book_id']) ? (string) $payload['book_id'] : null;
            $workId = $bookExtKey !== null ? ($bookToWork[$bookExtKey] ?? null) : null;
            $refText = is_string($payload['no_inbook'] ?? null) ? trim($payload['no_inbook']) : '';
            $pageText = is_string($payload['page_no'] ?? null) ? trim($payload['page_no']) : '';

            // §4.1.1: must have either original text or a resolvable citation.
            if ($nass === '' && $workId === null) {
                $result->addQuarantine(
                    $row['raw_record_id'],
                    QuarantineService::CATEGORY_INVALID_REQUIRED,
                    'narration_missing_text_and_citation',
                    ['source_key' => $row['source_key']]
                );

                continue;
            }

            $matnStart = isset($payload['matn_start']) && is_int($payload['matn_start']) ? $payload['matn_start'] : null;
            $matnEnd = isset($payload['matn_end']) && is_int($payload['matn_end']) ? $payload['matn_end'] : null;
            $matnSlice = null;

            if ($nass !== '' && $matnStart !== null && $matnEnd !== null) {
                $check = $context->offsetValidator->validateAndSlice($nass, $matnStart, $matnEnd, $context->offsetConvention);
                if (! $check['valid']) {
                    $result->addQuarantine(
                        $row['raw_record_id'],
                        QuarantineService::CATEGORY_INVALID_REQUIRED,
                        'narration_invalid_offset',
                        [
                            'source_key' => $row['source_key'],
                            'start' => $matnStart,
                            'end' => $matnEnd,
                            'convention' => $context->offsetConvention,
                            'reason' => $check['reason'],
                        ]
                    );

                    continue;
                }
                $matnSlice = $check['slice'];
            } else {
                $result->missingOptional++;
            }

            if (isset($existingNarrations[$row['source_key']])) {
                if (! $row['raw_changed']) {
                    $result->unchanged++;

                    continue;
                }

                $narrationId = $existingNarrations[$row['source_key']];
                $existing = $conn->table('hadith_narrations')->where('id', $narrationId)->first();
                if ($existing === null) {
                    $result->unchanged++;

                    continue;
                }

                // If original text changed, create a new versioned hadith_texts row with supersedes_id (§8).
                $newHash = $nass !== '' ? hash('sha256', $nass) : null;
                $oldHash = is_string($existing->full_original_text) ? hash('sha256', $existing->full_original_text) : null;

                if ($newHash !== null && $newHash !== $oldHash) {
                    $prevTextLink = $conn->table('narration_texts')
                        ->where('narration_id', $narrationId)
                        ->where('role', 'combined')
                        ->orderByDesc('id')
                        ->first();

                    $prevTextId = $prevTextLink !== null ? (int) $prevTextLink->text_id : null;
                    $prevRev = $prevTextId !== null
                        ? (int) ($conn->table('hadith_texts')->where('id', $prevTextId)->value('revision') ?? 1)
                        : 0;

                    $newTextId = (int) $conn->table('hadith_texts')->insertGetId([
                        'language_id' => $arLocaleId,
                        'original_text' => $nass,
                        'normalized_text' => NameNormalizer::normalize($nass),
                        'sha256' => $newHash,
                        'text_kind' => 'sanad_plus_matn',
                        'revision' => $prevRev + 1,
                        'supersedes_id' => $prevTextId,
                        'created_at' => now(),
                    ]);

                    $conn->table('hadith_narrations')->where('id', $narrationId)->update([
                        'full_original_text' => $nass,
                        'updated_at' => now(),
                    ]);

                    $conn->table('narration_texts')
                        ->where('narration_id', $narrationId)
                        ->where('role', 'combined')
                        ->where('ordinal', 0)
                        ->update(['text_id' => $newTextId]);

                    $result->updated++;
                } else {
                    $result->unchanged++;
                }

                continue;
            }

            $now = now();
            $citationId = null;
            if ($workId !== null) {
                $citationId = (int) $conn->table('source_citations')->insertGetId([
                    'work_id' => $workId,
                    'page' => $pageText !== '' && $pageText !== '0' ? $pageText : null,
                    'locator' => $refText !== '' ? $refText : null,
                    'raw_record_id' => $row['raw_record_id'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            // §2.1 & §4.4: attributed_person_id is NEVER populated with book author (pos=0).
            $narrationId = (int) $conn->table('hadith_narrations')->insertGetId([
                'public_id' => (string) Str::uuid(),
                'citation_id' => $citationId,
                'source_entry_key' => $row['source_key'],
                'attributed_person_id' => null,
                'attribution_type_id' => null,
                'full_original_text' => $nass !== '' ? $nass : null,
                'raw_record_id' => $row['raw_record_id'],
                'state' => $nass !== '' ? 'published' : 'staging_no_text',
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            if ($nass !== '') {
                $combinedTextId = (int) $conn->table('hadith_texts')->insertGetId([
                    'language_id' => $arLocaleId,
                    'original_text' => $nass,
                    'normalized_text' => NameNormalizer::normalize($nass),
                    'sha256' => hash('sha256', $nass),
                    'text_kind' => 'sanad_plus_matn',
                    'revision' => 1,
                    'supersedes_id' => null,
                    'created_at' => $now,
                ]);

                $conn->table('narration_texts')->insert([
                    'narration_id' => $narrationId,
                    'text_id' => $combinedTextId,
                    'role' => 'combined',
                    'ordinal' => 0,
                    'source_offsets' => null,
                    'offset_convention' => null,
                    'created_at' => $now,
                ]);

                if ($matnSlice !== null && trim($matnSlice) !== '') {
                    $matnTextId = (int) $conn->table('hadith_texts')->insertGetId([
                        'language_id' => $arLocaleId,
                        'original_text' => $matnSlice,
                        'normalized_text' => NameNormalizer::normalize($matnSlice),
                        'sha256' => hash('sha256', $matnSlice),
                        'text_kind' => 'full_matn',
                        'revision' => 1,
                        'supersedes_id' => null,
                        'created_at' => $now,
                    ]);

                    $conn->table('narration_texts')->insert([
                        'narration_id' => $narrationId,
                        'text_id' => $matnTextId,
                        'role' => 'primary_matn',
                        'ordinal' => 0,
                        'source_offsets' => json_encode(['start' => $matnStart, 'end' => $matnEnd], JSON_THROW_ON_ERROR),
                        'offset_convention' => $context->offsetConvention,
                        'created_at' => $now,
                    ]);
                }
            }

            if ($workId !== null && isset($workToScheme[$workId]) && $refText !== '') {
                $conn->table('hadith_references')->insert([
                    'narration_id' => $narrationId,
                    'numbering_scheme_id' => $workToScheme[$workId],
                    'reference_text' => $refText,
                    'volume' => null,
                    'page' => $pageText !== '' && $pageText !== '0' ? $pageText : null,
                    'bab' => null,
                    'created_at' => $now,
                ]);
            }

            $conn->table('import_mappings')->insert([
                'source_id' => $context->sourceId,
                'source_table' => 'hadiths',
                'external_id' => $row['source_key'],
                'target_type' => 'narration',
                'target_id' => $narrationId,
                'raw_record_id' => $row['raw_record_id'],
                'identity_state' => 'verified',
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $result->inserted++;
        }

        return $result;
    }
}
