<?php

declare(strict_types=1);

namespace App\Services\Import\Mappers;

use App\Services\Import\Contracts\ImportStepMapper;
use App\Services\Import\QuarantineService;
use App\Services\Import\StepContext;
use App\Services\Import\StepResult;
use App\Support\NameNormalizer;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SQLite3;

class AlemMapper implements ImportStepMapper
{
    public function stepCode(): string
    {
        return 'alems';
    }

    public function sourceTable(): string
    {
        return 'alems';
    }

    public function dependencies(): array
    {
        return [];
    }

    public function fetchChunk(SQLite3 $db, ?string $afterSourceKey, int $limit): array
    {
        $afterId = $afterSourceKey !== null ? (int) $afterSourceKey : 0;
        $stmt = $db->prepare(
            'SELECT id, name, nickname, shuhra, laqab, tabaka, death_year, rank_no, rank, notes
             FROM alems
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
                    'name' => $r['name'],
                    'nickname' => $r['nickname'],
                    'shuhra' => $r['shuhra'],
                    'laqab' => $r['laqab'],
                    'tabaka' => $r['tabaka'] !== null ? (int) $r['tabaka'] : null,
                    'death_year' => $r['death_year'] !== null ? (int) $r['death_year'] : null,
                    'rank_no' => $r['rank_no'] !== null ? (int) $r['rank_no'] : null,
                    'rank' => $r['rank'],
                    'notes' => $r['notes'],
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

        /** @var array<string, int> $existingMap */
        $existingMap = [];
        foreach ($conn->select(
            'SELECT external_id, target_id FROM import_mappings WHERE source_id = ? AND source_table = ? AND target_type = ? AND external_id = ANY(?)',
            [$context->sourceId, 'alems', 'person', '{'.implode(',', array_map(static fn (string $v): string => '"'.str_replace('"', '\\"', $v).'"', $externalIds)).'}']
        ) as $m) {
            $existingMap[(string) $m->external_id] = (int) $m->target_id;
        }

        $arLocaleId = $conn->table('locales')->where('code', 'ar')->value('id');
        $arLocaleId = is_numeric($arLocaleId) ? (int) $arLocaleId : null;

        $criticRoleId = $this->ensureRoleType($conn, 'hadith_critic');

        foreach ($rows as $row) {
            $payload = $row['payload'];
            $name = $this->cleanString($payload['name'] ?? null);
            $shuhra = $this->cleanString($payload['shuhra'] ?? null);
            $displayName = $name ?? $shuhra;

            if ($displayName === null) {
                $result->addQuarantine(
                    $row['raw_record_id'],
                    QuarantineService::CATEGORY_INVALID_REQUIRED,
                    'alem_missing_name',
                    ['source_key' => $row['source_key']]
                );

                continue;
            }

            $deathYear = $this->cleanYear($payload['death_year'] ?? null);
            $deathSummary = $deathYear !== null ? "{$deathYear} AH" : null;
            $notes = $this->cleanString($payload['notes'] ?? null);
            $canonicalAr = $this->isArabic($displayName) ? $displayName : null;

            if ($deathYear === null) {
                $result->missingOptional++;
            }

            if (isset($existingMap[$row['source_key']])) {
                $personId = $existingMap[$row['source_key']];
                if (! $row['raw_changed']) {
                    $result->unchanged++;

                    continue;
                }

                $existing = $conn->table('persons')->where('id', $personId)->first();
                if ($existing === null) {
                    $result->unchanged++;

                    continue;
                }

                $merge = $context->enrichment->mergeNonNull(
                    [
                        'canonical_name_ar' => $existing->canonical_name_ar,
                        'death_date_summary' => $existing->death_date_summary,
                    ],
                    [
                        'canonical_name_ar' => $canonicalAr,
                        'death_date_summary' => $deathSummary,
                    ]
                );

                if ($merge['changed']) {
                    $conn->table('persons')->where('id', $personId)->update([
                        'canonical_name_ar' => $merge['merged']['canonical_name_ar'],
                        'death_date_summary' => $merge['merged']['death_date_summary'],
                        'updated_at' => now(),
                    ]);
                    $result->updated++;
                } else {
                    $result->unchanged++;
                }

                continue;
            }

            $now = now();
            $personId = (int) $conn->table('persons')->insertGetId([
                'public_id' => (string) Str::uuid(),
                'canonical_name_ar' => $canonicalAr,
                'display_name_fallback' => $displayName,
                'is_stub' => false,
                'birth_date_summary' => null,
                'death_date_summary' => $deathSummary,
                'identity_state' => 'verified',
                'raw_record_id' => $row['raw_record_id'],
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $conn->table('person_names')->insert([
                'person_id' => $personId,
                'locale_id' => $this->isArabic($displayName) ? $arLocaleId : null,
                'name' => $displayName,
                'normalized_name' => NameNormalizer::normalize($displayName),
                'name_type' => 'primary',
                'raw_record_id' => $row['raw_record_id'],
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            if ($shuhra !== null && $shuhra !== $displayName) {
                $conn->table('person_names')->insert([
                    'person_id' => $personId,
                    'locale_id' => $this->isArabic($shuhra) ? $arLocaleId : null,
                    'name' => $shuhra,
                    'normalized_name' => NameNormalizer::normalize($shuhra),
                    'name_type' => 'known',
                    'raw_record_id' => $row['raw_record_id'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            $conn->statement(
                'INSERT INTO person_roles (person_id, role_type_id, citation_id, raw_record_id, review_state, created_at, updated_at)
                 VALUES (?, ?, NULL, ?, ?, NOW(), NOW())
                 ON CONFLICT (person_id, role_type_id) WHERE citation_id IS NULL DO NOTHING',
                [$personId, $criticRoleId, $row['raw_record_id'], 'pending_review']
            );

            if ($deathYear !== null) {
                $conn->table('person_date_assertions')->insert([
                    'person_id' => $personId,
                    'event' => 'death',
                    'calendar' => 'hijri',
                    'year_from' => $deathYear,
                    'year_to' => $deathYear,
                    'raw_text' => (string) $deathYear,
                    'precision' => 'year',
                    'raw_record_id' => $row['raw_record_id'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            if ($notes !== null) {
                $conn->table('person_biographies')->insert([
                    'person_id' => $personId,
                    'locale_id' => $this->isArabic($notes) ? $arLocaleId : null,
                    'text' => $notes,
                    'citation_id' => null,
                    'raw_record_id' => $row['raw_record_id'],
                    'revision' => 1,
                    'review_state' => 'imported_unverified',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            $conn->table('import_mappings')->insert([
                'source_id' => $context->sourceId,
                'source_table' => 'alems',
                'external_id' => $row['source_key'],
                'target_type' => 'person',
                'target_id' => $personId,
                'raw_record_id' => $row['raw_record_id'],
                'identity_state' => 'verified',
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $result->inserted++;
        }

        return $result;
    }

    private function ensureRoleType(Connection $conn, string $code): int
    {
        $id = $conn->table('person_role_types')->where('code', $code)->value('id');
        if (is_numeric($id)) {
            return (int) $id;
        }

        return (int) $conn->table('person_role_types')->insertGetId([
            'code' => $code,
            'state' => 'active',
            'created_at' => now(),
        ]);
    }

    private function cleanString(mixed $val): ?string
    {
        if (! is_string($val)) {
            return null;
        }
        $t = trim($val);

        return $t === '' ? null : $t;
    }

    private function cleanYear(mixed $val): ?int
    {
        if (! is_numeric($val)) {
            return null;
        }
        $y = (int) $val;

        return ($y === 0 || $y < -200 || $y > 2000) ? null : $y;
    }

    private function isArabic(string $text): bool
    {
        return preg_match('/\p{Arabic}/u', $text) === 1;
    }
}
