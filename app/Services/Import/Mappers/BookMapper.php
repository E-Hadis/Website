<?php

declare(strict_types=1);

namespace App\Services\Import\Mappers;

use App\Services\Import\Contracts\ImportStepMapper;
use App\Services\Import\QuarantineService;
use App\Services\Import\StepContext;
use App\Services\Import\StepResult;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SQLite3;

class BookMapper implements ImportStepMapper
{
    public function stepCode(): string
    {
        return 'books';
    }

    public function sourceTable(): string
    {
        return 'books';
    }

    public function dependencies(): array
    {
        return [];
    }

    public function fetchChunk(SQLite3 $db, ?string $afterSourceKey, int $limit): array
    {
        $afterId = $afterSourceKey !== null ? (int) $afterSourceKey : 0;
        $stmt = $db->prepare(
            'SELECT id, name, author_no, author_name, author_death_year, city, dar, tabaa, tasnif_no, tasnif, hadith_qty
             FROM books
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
                    'author_no' => $r['author_no'] !== null ? (int) $r['author_no'] : null,
                    'author_name' => $r['author_name'],
                    'author_death_year' => $r['author_death_year'] !== null ? (int) $r['author_death_year'] : null,
                    'city' => $r['city'],
                    'dar' => $r['dar'],
                    'tabaa' => $r['tabaa'],
                    'tasnif_no' => $r['tasnif_no'] !== null ? (int) $r['tasnif_no'] : null,
                    'tasnif' => $r['tasnif'],
                    'hadith_qty' => $r['hadith_qty'] !== null ? (int) $r['hadith_qty'] : null,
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
            [$context->sourceId, 'books', 'work', '{'.implode(',', array_map(static fn (string $v): string => '"'.str_replace('"', '\\"', $v).'"', $externalIds)).'}']
        ) as $m) {
            $existingMap[(string) $m->external_id] = (int) $m->target_id;
        }

        $arLocaleId = $conn->table('locales')->where('code', 'ar')->value('id');
        $arLocaleId = is_numeric($arLocaleId) ? (int) $arLocaleId : null;

        $sourceLicenseId = $conn->table('data_sources')->where('id', $context->sourceId)->value('license_id');
        $sourceLicenseId = is_numeric($sourceLicenseId) ? (int) $sourceLicenseId : null;

        foreach ($rows as $row) {
            $payload = $row['payload'];
            $title = is_string($payload['name'] ?? null) ? trim($payload['name']) : '';

            if (((int) ($payload['rights_blocked'] ?? 0)) === 1) {
                $result->addQuarantine(
                    $row['raw_record_id'],
                    QuarantineService::CATEGORY_RIGHTS_BLOCKED,
                    'book_rights_blocked',
                    ['source_key' => $row['source_key']]
                );

                continue;
            }

            if ($title === '') {
                $result->addQuarantine(
                    $row['raw_record_id'],
                    QuarantineService::CATEGORY_INVALID_REQUIRED,
                    'book_missing_title',
                    ['source_key' => $row['source_key']]
                );

                continue;
            }

            $publisher = $this->cleanNullableString($payload['dar'] ?? null);
            $editionLabel = $this->cleanNullableString($payload['tabaa'] ?? null);
            $city = $this->cleanNullableString($payload['city'] ?? null);
            $pubYear = $this->extractValidYear($payload['publication_year'] ?? null);
            $authorName = $this->cleanNullableString($payload['author_name'] ?? null);

            if ($publisher === null && $editionLabel === null && $city === null && $pubYear === null) {
                $result->missingOptional++;
            }
            if ($authorName === null) {
                $result->missingOptional++;
            }

            if (isset($existingMap[$row['source_key']])) {
                $workId = $existingMap[$row['source_key']];

                if (! $row['raw_changed']) {
                    $result->unchanged++;

                    continue;
                }

                $existingWork = $conn->table('works')->where('id', $workId)->first();
                if ($existingWork === null) {
                    $result->unchanged++;

                    continue;
                }

                $merge = $context->enrichment->mergeNonNull(
                    [
                        'original_title' => $existingWork->original_title,
                        'primary_language_id' => $existingWork->primary_language_id,
                    ],
                    [
                        'original_title' => $title,
                        'primary_language_id' => $arLocaleId,
                    ]
                );

                $workUpdated = false;
                if ($merge['changed']) {
                    $conn->table('works')->where('id', $workId)->update([
                        'original_title' => $merge['merged']['original_title'],
                        'primary_language_id' => $merge['merged']['primary_language_id'],
                        'updated_at' => now(),
                    ]);
                    $workUpdated = true;
                }

                $editionUpdated = $this->upsertEditionIfPresent(
                    conn: $conn,
                    context: $context,
                    workId: $workId,
                    localeId: $arLocaleId,
                    licenseId: $sourceLicenseId,
                    publisher: $publisher,
                    editionLabel: $editionLabel,
                    city: $city,
                    pubYear: $pubYear,
                );

                if ($workUpdated || $editionUpdated) {
                    $result->updated++;
                } else {
                    $result->unchanged++;
                }

                continue;
            }

            $now = now();
            $workId = (int) $conn->table('works')->insertGetId([
                'public_id' => (string) Str::uuid(),
                'original_title' => $title,
                'work_type' => null,
                'primary_language_id' => $arLocaleId,
                'publication_state' => 'published',
                'raw_record_id' => $row['raw_record_id'],
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $conn->table('work_titles')->insert([
                'work_id' => $workId,
                'locale_id' => $arLocaleId,
                'title' => $title,
                'title_type' => $arLocaleId !== null ? 'primary' : 'known',
                'citation_id' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $editionId = $this->createEditionIfPresent(
                conn: $conn,
                workId: $workId,
                localeId: $arLocaleId,
                licenseId: $sourceLicenseId,
                publisher: $publisher,
                editionLabel: $editionLabel,
                city: $city,
                pubYear: $pubYear,
            );

            $conn->table('numbering_schemes')->insert([
                'work_id' => $workId,
                'edition_id' => $editionId,
                'code' => "hadith-kg-book-{$row['source_key']}",
                'name' => 'Hadith-KG Book Numbering',
                'version' => $context->sourceVersion->external_version,
                'created_at' => $now,
            ]);

            if ($sourceLicenseId !== null) {
                $conn->table('attribution_records')->insert([
                    'data_source_id' => $context->sourceId,
                    'source_version_id' => $context->sourceVersion->id,
                    'license_id' => $sourceLicenseId,
                    'target_type' => 'work',
                    'target_id' => $workId,
                    'attribution_text' => 'Imported from emadjumaah/hadith-kg (CC BY 4.0)',
                    'rights_state' => 'pending',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            $conn->table('import_mappings')->insert([
                'source_id' => $context->sourceId,
                'source_table' => 'books',
                'external_id' => $row['source_key'],
                'target_type' => 'work',
                'target_id' => $workId,
                'raw_record_id' => $row['raw_record_id'],
                'identity_state' => 'verified',
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $result->inserted++;
        }

        return $result;
    }

    private function createEditionIfPresent(
        Connection $conn,
        int $workId,
        ?int $localeId,
        ?int $licenseId,
        ?string $publisher,
        ?string $editionLabel,
        ?string $city,
        ?int $pubYear,
    ): ?int {
        if ($publisher === null && $editionLabel === null && $city === null && $pubYear === null) {
            return null;
        }

        $identifiers = [];
        if ($city !== null) {
            $identifiers['publication_city'] = $city;
        }

        $now = now();

        return (int) $conn->table('work_editions')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'work_id' => $workId,
            'locale_id' => $localeId,
            'publisher' => $publisher,
            'publication_year' => $pubYear,
            'edition_label' => $editionLabel,
            'license_id' => $licenseId,
            'identifiers' => json_encode($identifiers, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'state' => 'published',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function upsertEditionIfPresent(
        Connection $conn,
        StepContext $context,
        int $workId,
        ?int $localeId,
        ?int $licenseId,
        ?string $publisher,
        ?string $editionLabel,
        ?string $city,
        ?int $pubYear,
    ): bool {
        if ($publisher === null && $editionLabel === null && $city === null && $pubYear === null) {
            return false;
        }

        $existing = $conn->table('work_editions')->where('work_id', $workId)->orderBy('id')->first();
        if ($existing === null) {
            $this->createEditionIfPresent($conn, $workId, $localeId, $licenseId, $publisher, $editionLabel, $city, $pubYear);

            return true;
        }

        $merge = $context->enrichment->mergeNonNull(
            [
                'publisher' => $existing->publisher,
                'publication_year' => $existing->publication_year,
                'edition_label' => $existing->edition_label,
            ],
            [
                'publisher' => $publisher,
                'publication_year' => $pubYear,
                'edition_label' => $editionLabel,
            ],
        );

        if (! $merge['changed']) {
            return false;
        }

        $conn->table('work_editions')->where('id', $existing->id)->update([
            'publisher' => $merge['merged']['publisher'],
            'publication_year' => $merge['merged']['publication_year'],
            'edition_label' => $merge['merged']['edition_label'],
            'updated_at' => now(),
        ]);

        return true;
    }

    private function cleanNullableString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    private function extractValidYear(mixed $value): ?int
    {
        if (! is_numeric($value)) {
            return null;
        }

        $year = (int) $value;
        // Reject fake default years like 0 or negative/impossible values (§4.1.1).
        if ($year <= 0 || $year > 3000) {
            return null;
        }

        return $year;
    }
}
