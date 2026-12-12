<?php

declare(strict_types=1);

namespace App\Services\Import;

use Illuminate\Support\Facades\DB;
use PDO;
use RuntimeException;

class StagingCopier
{
    /**
     * Bulk-copy a chunk of source rows into staging.import_batches via native PostgreSQL COPY FROM STDIN.
     * Staging writes never fire canonical outbox triggers (§6.4.1).
     *
     * @param  list<array{source_key: string, payload: array<string, mixed>}>  $rows
     * @return list<array{source_key: string, payload: array<string, mixed>, payload_sha256: string}>
     */
    public function copyBatch(int $runId, string $stepCode, int $chunkNo, array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $prepared = [];
        $copyLines = [];

        foreach ($rows as $row) {
            $json = json_encode($row['payload'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $sha256 = hash('sha256', $json);

            $prepared[] = [
                'source_key' => $row['source_key'],
                'payload' => $row['payload'],
                'payload_sha256' => $sha256,
            ];

            $copyLines[] = implode("\t", [
                (string) $runId,
                $this->escapeCopyValue($stepCode),
                (string) $chunkNo,
                $this->escapeCopyValue($row['source_key']),
                $this->escapeCopyValue($json),
                $sha256,
            ]);
        }

        /** @var PDO $pdo */
        $pdo = DB::connection('pgsql_direct')->getPdo();

        $ok = $pdo->pgsqlCopyFromArray(
            'staging.import_batches (run_id, step_code, chunk_no, source_key, payload, payload_sha256)',
            $copyLines,
            "\t",
            '\\N',
        );

        if ($ok !== true) {
            throw new RuntimeException("PostgreSQL COPY into staging.import_batches failed for run #{$runId}, step [{$stepCode}], chunk #{$chunkNo}.");
        }

        return $prepared;
    }

    /**
     * Upsert raw_records from the staged chunk in a single set-based SQL statement.
     * Returns a map of source_key => ['id' => int, 'changed' => bool].
     *
     * @return array<string, array{id: int, changed: bool}>
     */
    public function upsertRawRecordsFromStaging(
        int $sourceVersionId,
        int $runId,
        string $stepCode,
        int $chunkNo,
        string $sourceTable,
    ): array {
        $rows = DB::connection('pgsql_direct')->select(<<<'SQL'
            INSERT INTO raw_records (source_version_id, source_table, source_key, raw_json, content_hash, created_at)
            SELECT :source_version_id, :source_table, s.source_key, s.payload, s.payload_sha256, NOW()
            FROM staging.import_batches s
            WHERE s.run_id = :run_id
              AND s.step_code = :step_code
              AND s.chunk_no = :chunk_no
            ON CONFLICT (source_version_id, source_table, source_key)
            DO UPDATE SET
                raw_json = EXCLUDED.raw_json,
                content_hash = EXCLUDED.content_hash
            WHERE raw_records.content_hash IS DISTINCT FROM EXCLUDED.content_hash
            RETURNING id, source_key, (xmax = 0 OR content_hash IS NOT NULL) AS was_written
        SQL, [
            'source_version_id' => $sourceVersionId,
            'source_table' => $sourceTable,
            'run_id' => $runId,
            'step_code' => $stepCode,
            'chunk_no' => $chunkNo,
        ]);

        $writtenKeys = [];
        foreach ($rows as $r) {
            $writtenKeys[(string) $r->source_key] = [
                'id' => (int) $r->id,
                'changed' => true,
            ];
        }

        // Fetch unchanged rows that were skipped by the WHERE clause in ON CONFLICT DO UPDATE.
        $allRows = DB::connection('pgsql_direct')->select(<<<'SQL'
            SELECT r.id, r.source_key
            FROM raw_records r
            JOIN staging.import_batches s
              ON s.source_key = r.source_key
            WHERE r.source_version_id = :source_version_id
              AND r.source_table = :source_table
              AND s.run_id = :run_id
              AND s.step_code = :step_code
              AND s.chunk_no = :chunk_no
        SQL, [
            'source_version_id' => $sourceVersionId,
            'source_table' => $sourceTable,
            'run_id' => $runId,
            'step_code' => $stepCode,
            'chunk_no' => $chunkNo,
        ]);

        $result = [];
        foreach ($allRows as $r) {
            $key = (string) $r->source_key;
            $result[$key] = [
                'id' => (int) $r->id,
                'changed' => isset($writtenKeys[$key]),
            ];
        }

        return $result;
    }

    public function clearChunk(int $runId, string $stepCode, int $chunkNo): void
    {
        DB::connection('pgsql_direct')->delete(
            'DELETE FROM staging.import_batches WHERE run_id = ? AND step_code = ? AND chunk_no = ?',
            [$runId, $stepCode, $chunkNo]
        );
    }

    public function clearRun(int $runId): void
    {
        DB::connection('pgsql_direct')->delete(
            'DELETE FROM staging.import_batches WHERE run_id = ?',
            [$runId]
        );
    }

    private function escapeCopyValue(string $value): string
    {
        return str_replace(
            ['\\', "\t", "\n", "\r"],
            ['\\\\', '\\t', '\\n', '\\r'],
            $value
        );
    }
}
