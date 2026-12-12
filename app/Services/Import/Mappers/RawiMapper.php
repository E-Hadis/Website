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

class RawiMapper implements ImportStepMapper
{
    public function stepCode(): string
    {
        return 'rawis';
    }

    public function sourceTable(): string
    {
        return 'rawis';
    }

    public function dependencies(): array
    {
        return [];
    }

    public function fetchChunk(SQLite3 $db, ?string $afterSourceKey, int $limit): array
    {
        $afterId = $afterSourceKey !== null ? (int) $afterSourceKey : 0;
        $stmt = $db->prepare(
            'SELECT id, name, nickname, rank_no, rank, tabaka, birth_year, birth_year_raw, death_year, death_year_raw,
                    profession, nasab, iqama, death_place, is_stub
             FROM rawis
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
                    'rank_no' => $r['rank_no'] !== null ? (int) $r['rank_no'] : null,
                    'rank' => $r['rank'],
                    'tabaka' => $r['tabaka'] !== null ? (int) $r['tabaka'] : null,
                    'birth_year' => $r['birth_year'] !== null ? (int) $r['birth_year'] : null,
                    'birth_year_raw' => $r['birth_year_raw'],
                    'death_year' => $r['death_year'] !== null ? (int) $r['death_year'] : null,
                    'death_year_raw' => $r['death_year_raw'],
                    'profession' => $r['profession'],
                    'nasab' => $r['nasab'],
                    'iqama' => $r['iqama'],
                    'death_place' => $r['death_place'],
                    'is_stub' => (int) ($r['is_stub'] ?? 0),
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
            [$context->sourceId, 'rawis', 'person', '{'.implode(',', array_map(static fn (string $v): string => '"'.str_replace('"', '\\"', $v).'"', $externalIds)).'}']
        ) as $m) {
            $existingMap[(string) $m->external_id] = (int) $m->target_id;
        }

        $arLocaleId = $conn->table('locales')->where('code', 'ar')->value('id');
        $arLocaleId = is_numeric($arLocaleId) ? (int) $arLocaleId : null;

        $narratorRoleId = $this->ensureRoleType($conn, 'narrator');
        $companionRoleId = $this->ensureRoleType($conn, 'companion');

        foreach ($rows as $row) {
            $payload = $row['payload'];
            $name = $this->cleanString($payload['name'] ?? null);
            $nickname = $this->cleanString($payload['nickname'] ?? null);
            $displayName = $name ?? $nickname;

            if ($displayName === null) {
                $result->addQuarantine(
                    $row['raw_record_id'],
                    QuarantineService::CATEGORY_INVALID_REQUIRED,
                    'rawi_missing_name',
                    ['source_key' => $row['source_key']]
                );

                continue;
            }

            $isStub = ((int) ($payload['is_stub'] ?? 0)) === 1;
            $rank = $this->cleanString($payload['rank'] ?? null);
            $birthYear = $this->cleanYear($payload['birth_year'] ?? null);
            $birthRaw = $this->cleanString($payload['birth_year_raw'] ?? null);
            $deathYear = $this->cleanYear($payload['death_year'] ?? null);
            $deathRaw = $this->cleanString($payload['death_year_raw'] ?? null);
            $iqama = $this->cleanString($payload['iqama'] ?? null);
            $deathPlace = $this->cleanString($payload['death_place'] ?? null);

            if ($isStub) {
                $result->unresolvedIdentity++;
            }
            if ($deathYear === null && $deathRaw === null) {
                $result->missingOptional++;
            }

            $deathSummary = $deathYear !== null ? "{$deathYear} AH" : $deathRaw;
            $birthSummary = $birthYear !== null ? "{$birthYear} AH" : $birthRaw;
            $canonicalAr = $this->isArabic($displayName) && ! $isStub ? $displayName : null;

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
                        'birth_date_summary' => $existing->birth_date_summary,
                        'death_date_summary' => $existing->death_date_summary,
                    ],
                    [
                        'canonical_name_ar' => $canonicalAr,
                        'birth_date_summary' => $birthSummary,
                        'death_date_summary' => $deathSummary,
                    ]
                );

                $didUpdate = false;
                if ($merge['changed']) {
                    $conn->table('persons')->where('id', $personId)->update([
                        'canonical_name_ar' => $merge['merged']['canonical_name_ar'],
                        'birth_date_summary' => $merge['merged']['birth_date_summary'],
                        'death_date_summary' => $merge['merged']['death_date_summary'],
                        'updated_at' => now(),
                    ]);
                    $didUpdate = true;
                }

                $datesAdded = $this->upsertDatesIfPresent($conn, $personId, $row['raw_record_id'], $birthYear, $birthRaw, $deathYear, $deathRaw);
                $placesAdded = $this->upsertPlacesIfPresent($conn, $personId, $iqama, $deathPlace);

                if ($didUpdate || $datesAdded || $placesAdded) {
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
                'is_stub' => $isStub,
                'birth_date_summary' => $birthSummary,
                'death_date_summary' => $deathSummary,
                'identity_state' => $isStub ? 'stub' : 'verified',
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

            if ($nickname !== null && $nickname !== $displayName) {
                $conn->table('person_names')->insert([
                    'person_id' => $personId,
                    'locale_id' => $this->isArabic($nickname) ? $arLocaleId : null,
                    'name' => $nickname,
                    'normalized_name' => NameNormalizer::normalize($nickname),
                    'name_type' => 'known',
                    'raw_record_id' => $row['raw_record_id'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            $this->attachRole($conn, $personId, $narratorRoleId, $row['raw_record_id']);
            if ($rank !== null && str_contains($rank, 'صحابي')) {
                $this->attachRole($conn, $personId, $companionRoleId, $row['raw_record_id']);
            }

            $this->upsertDatesIfPresent($conn, $personId, $row['raw_record_id'], $birthYear, $birthRaw, $deathYear, $deathRaw);
            $this->upsertPlacesIfPresent($conn, $personId, $iqama, $deathPlace);

            $conn->table('import_mappings')->insert([
                'source_id' => $context->sourceId,
                'source_table' => 'rawis',
                'external_id' => $row['source_key'],
                'target_type' => 'person',
                'target_id' => $personId,
                'raw_record_id' => $row['raw_record_id'],
                'identity_state' => $isStub ? 'candidate' : 'verified',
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

    private function attachRole(Connection $conn, int $personId, int $roleTypeId, int $rawRecordId): void
    {
        $conn->statement(
            'INSERT INTO person_roles (person_id, role_type_id, citation_id, raw_record_id, review_state, created_at, updated_at)
             VALUES (?, ?, NULL, ?, ?, NOW(), NOW())
             ON CONFLICT (person_id, role_type_id) WHERE citation_id IS NULL DO NOTHING',
            [$personId, $roleTypeId, $rawRecordId, 'pending_review']
        );
    }

    private function upsertDatesIfPresent(
        Connection $conn,
        int $personId,
        int $rawRecordId,
        ?int $birthYear,
        ?string $birthRaw,
        ?int $deathYear,
        ?string $deathRaw,
    ): bool {
        $added = false;
        if ($birthYear !== null || $birthRaw !== null) {
            $exists = $conn->table('person_date_assertions')
                ->where('person_id', $personId)
                ->where('event', 'birth')
                ->exists();
            if (! $exists) {
                $conn->table('person_date_assertions')->insert([
                    'person_id' => $personId,
                    'event' => 'birth',
                    'calendar' => 'hijri',
                    'year_from' => $birthYear,
                    'year_to' => $birthYear,
                    'raw_text' => $birthRaw,
                    'precision' => $birthYear !== null ? 'year' : 'unknown',
                    'raw_record_id' => $rawRecordId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $added = true;
            }
        }

        if ($deathYear !== null || $deathRaw !== null) {
            $exists = $conn->table('person_date_assertions')
                ->where('person_id', $personId)
                ->where('event', 'death')
                ->exists();
            if (! $exists) {
                $conn->table('person_date_assertions')->insert([
                    'person_id' => $personId,
                    'event' => 'death',
                    'calendar' => 'hijri',
                    'year_from' => $deathYear,
                    'year_to' => $deathYear,
                    'raw_text' => $deathRaw,
                    'precision' => $deathYear !== null ? 'year' : 'unknown',
                    'raw_record_id' => $rawRecordId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $added = true;
            }
        }

        return $added;
    }

    private function upsertPlacesIfPresent(Connection $conn, int $personId, ?string $iqama, ?string $deathPlace): bool
    {
        $added = false;
        foreach (['residence' => $iqama, 'deathplace' => $deathPlace] as $relType => $placeName) {
            if ($placeName === null) {
                continue;
            }

            $placeId = $conn->table('places')->where('name', $placeName)->value('id');
            if (! is_numeric($placeId)) {
                $placeId = (int) $conn->table('places')->insertGetId([
                    'name' => $placeName,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            } else {
                $placeId = (int) $placeId;
            }

            $inserted = $conn->table('person_places')->insertOrIgnore([
                'person_id' => $personId,
                'place_id' => $placeId,
                'relation_type' => $relType,
                'citation_id' => null,
                'created_at' => now(),
            ]);

            if ($inserted > 0) {
                $added = true;
            }
        }

        return $added;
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
