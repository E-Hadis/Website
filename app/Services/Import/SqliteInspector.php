<?php

declare(strict_types=1);

namespace App\Services\Import;

use RuntimeException;
use SQLite3;

class SqliteInspector
{
    private const SQLITE_MAGIC_HEADER = "SQLite format 3\0";

    /**
     * Inspect a SQLite database strictly in read-only mode and produce a structured manifest.
     *
     * @return array<string, mixed>
     */
    public function inspect(
        string $path,
        ?string $expectedSha256 = null,
        ?string $dataReportPath = null,
        string $sourceKey = 'hadith-kg',
        string $externalVersion = 'pinned',
        int $sampleLimit = 20,
    ): array {
        $this->assertReadableSqliteFile($path);

        $byteSize = filesize($path);
        if ($byteSize === false) {
            throw new RuntimeException("Unable to determine file size for [{$path}].");
        }

        $sha256 = hash_file('sha256', $path);
        if ($sha256 === false) {
            throw new RuntimeException("Unable to compute SHA-256 checksum for [{$path}].");
        }

        if ($expectedSha256 !== null && $expectedSha256 !== '') {
            $normalizedExpected = strtolower(trim($expectedSha256));
            if (! hash_equals($normalizedExpected, strtolower($sha256))) {
                throw new RuntimeException(
                    "SHA-256 checksum mismatch for [{$path}]: expected [{$normalizedExpected}], got [{$sha256}]."
                );
            }
        }

        $db = new SQLite3($path, SQLITE3_OPEN_READONLY);

        try {
            $db->busyTimeout(5000);

            $tables = $this->inspectTables($db);
            $tableNames = array_column($tables, 'name');

            $meta = in_array('meta', $tableNames, true) ? $this->readMetaTable($db) : [];
            $posZeroSemantics = $this->probePosZeroSemantics($db, $tableNames, $sampleLimit);
            $offsetConvention = $this->probeOffsetConvention($db, $tableNames, $sampleLimit);
            $dataReportDiff = $this->compareDataReport($tables, $dataReportPath);

            /** @var array<string, string> $provenanceNotes */
            $provenanceNotes = config('imports.hadith_kg.provenance_notes', []);

            return [
                'manifest_version' => 1,
                'inspected_at' => now()->toIso8601String(),
                'source_key' => $sourceKey,
                'external_version' => $externalVersion,
                'path' => $path,
                'byte_size' => $byteSize,
                'sha256' => $sha256,
                'table_count' => count($tables),
                'tables' => $tables,
                'meta' => $meta,
                'pos_zero_semantics' => $posZeroSemantics,
                'offset_convention' => $offsetConvention,
                'data_report_diff' => $dataReportDiff,
                'provenance_notes' => $provenanceNotes,
                'memory_peak_mb' => round(memory_get_peak_usage(true) / (1024 * 1024), 2),
            ];
        } finally {
            $db->close();
        }
    }

    private function assertReadableSqliteFile(string $path): void
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new RuntimeException("SQLite file does not exist or is not readable: [{$path}].");
        }

        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException("Unable to open SQLite file for header verification: [{$path}].");
        }

        try {
            $header = fread($handle, 16);
        } finally {
            fclose($handle);
        }

        if ($header !== self::SQLITE_MAGIC_HEADER) {
            throw new RuntimeException("File [{$path}] is not a valid SQLite 3 database (invalid magic header).");
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function inspectTables(SQLite3 $db): array
    {
        $result = $db->query(
            "SELECT name, sql FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name"
        );

        if ($result === false) {
            throw new RuntimeException('Failed to query sqlite_master: '.$db->lastErrorMsg());
        }

        $tables = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $name = (string) $row['name'];
            $quoted = $this->quoteIdentifier($name);

            $count = (int) $db->querySingle("SELECT COUNT(*) FROM {$quoted}");

            $tables[] = [
                'name' => $name,
                'row_count' => $count,
                'ddl' => (string) ($row['sql'] ?? ''),
                'columns' => $this->readColumns($db, $quoted),
                'indexes' => $this->readIndexes($db, $quoted),
                'foreign_keys' => $this->readForeignKeys($db, $quoted),
            ];
        }

        return $tables;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function readColumns(SQLite3 $db, string $quotedTable): array
    {
        $result = $db->query("PRAGMA table_info({$quotedTable})");
        if ($result === false) {
            return [];
        }

        $columns = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $columns[] = [
                'cid' => (int) $row['cid'],
                'name' => (string) $row['name'],
                'type' => (string) $row['type'],
                'notnull' => ((int) $row['notnull']) === 1,
                'default' => $row['dflt_value'],
                'pk' => (int) $row['pk'],
            ];
        }

        return $columns;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function readIndexes(SQLite3 $db, string $quotedTable): array
    {
        $result = $db->query("PRAGMA index_list({$quotedTable})");
        if ($result === false) {
            return [];
        }

        $indexes = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $indexName = (string) $row['name'];
            $quotedIndex = $this->quoteIdentifier($indexName);
            $cols = [];

            $infoResult = $db->query("PRAGMA index_info({$quotedIndex})");
            if ($infoResult !== false) {
                while (($colRow = $infoResult->fetchArray(SQLITE3_ASSOC)) !== false) {
                    $cols[] = (string) $colRow['name'];
                }
            }

            $indexes[] = [
                'name' => $indexName,
                'unique' => ((int) $row['unique']) === 1,
                'origin' => (string) $row['origin'],
                'partial' => ((int) ($row['partial'] ?? 0)) === 1,
                'columns' => $cols,
            ];
        }

        return $indexes;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function readForeignKeys(SQLite3 $db, string $quotedTable): array
    {
        $result = $db->query("PRAGMA foreign_key_list({$quotedTable})");
        if ($result === false) {
            return [];
        }

        $fks = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $fks[] = [
                'table' => (string) $row['table'],
                'from' => (string) $row['from'],
                'to' => (string) $row['to'],
            ];
        }

        return $fks;
    }

    /**
     * @return array<string, string>
     */
    private function readMetaTable(SQLite3 $db): array
    {
        $result = $db->query('SELECT key, value FROM meta ORDER BY key');
        if ($result === false) {
            return [];
        }

        $meta = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $meta[(string) $row['key']] = (string) $row['value'];
        }

        return $meta;
    }

    /**
     * Empirically verify sanad_rawis.pos=0 semantics and chain direction.
     *
     * @param  list<string>  $tableNames
     * @return array<string, mixed>
     */
    private function probePosZeroSemantics(SQLite3 $db, array $tableNames, int $sampleLimit): array
    {
        $required = ['sanad_rawis', 'sanads', 'hadiths', 'books', 'rawis'];
        foreach ($required as $table) {
            if (! in_array($table, $tableNames, true)) {
                return [
                    'verified' => false,
                    'reason' => "Missing required table [{$table}] for pos=0 probe.",
                    'samples' => [],
                ];
            }
        }

        $stmt = $db->prepare(
            'SELECT s.id AS sanad_id, b.id AS book_id, b.name AS book_name, b.author_name,
                    sr0.rawi_id AS pos0_rawi_id, r0.name AS pos0_name, r0.rank AS pos0_rank,
                    sr_max.pos AS max_pos, sr_max.rawi_id AS max_pos_rawi_id,
                    rmax.name AS max_pos_name, rmax.rank AS max_pos_rank
             FROM sanads s
             JOIN hadiths h ON h.id = s.hadith_id
             JOIN books b ON b.id = h.book_id
             JOIN sanad_rawis sr0 ON sr0.sanad_id = s.id AND sr0.pos = 0
             JOIN rawis r0 ON r0.id = sr0.rawi_id
             JOIN sanad_rawis sr_max ON sr_max.sanad_id = s.id
                  AND sr_max.pos = (SELECT MAX(pos) FROM sanad_rawis WHERE sanad_id = s.id)
             JOIN rawis rmax ON rmax.id = sr_max.rawi_id
             WHERE sr_max.pos > 0
             LIMIT :limit'
        );

        if ($stmt === false) {
            return ['verified' => false, 'reason' => 'Failed to prepare pos=0 probe query.', 'samples' => []];
        }

        $stmt->bindValue(':limit', $sampleLimit, SQLITE3_INTEGER);
        $result = $stmt->execute();
        if ($result === false) {
            return ['verified' => false, 'reason' => 'Failed to execute pos=0 probe query.', 'samples' => []];
        }

        $samples = [];
        $pos0MatchesAuthor = 0;
        $maxPosIsCompanion = 0;

        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $authorName = (string) $row['author_name'];
            $pos0Name = (string) $row['pos0_name'];
            $maxPosRank = (string) ($row['max_pos_rank'] ?? '');

            $authorMatched = $this->namesOverlap($authorName, $pos0Name);
            if ($authorMatched) {
                $pos0MatchesAuthor++;
            }
            if (str_contains($maxPosRank, 'صحابي')) {
                $maxPosIsCompanion++;
            }

            $samples[] = [
                'sanad_id' => (int) $row['sanad_id'],
                'book_id' => (int) $row['book_id'],
                'book_name' => (string) $row['book_name'],
                'book_author_name' => $authorName,
                'pos0_rawi_id' => (int) $row['pos0_rawi_id'],
                'pos0_name' => $pos0Name,
                'pos0_matches_book_author' => $authorMatched,
                'max_pos' => (int) $row['max_pos'],
                'max_pos_name' => (string) $row['max_pos_name'],
                'max_pos_rank' => $maxPosRank,
            ];
        }

        $sampleCount = count($samples);

        return [
            'verified' => $sampleCount > 0 && $pos0MatchesAuthor > 0,
            'sample_count' => $sampleCount,
            'pos0_matches_book_author_count' => $pos0MatchesAuthor,
            'max_pos_companion_count' => $maxPosIsCompanion,
            'direction' => 'pos=0 is book author/collector; ascending pos moves toward companion/attributed source; canonical transmission edge direction is max_pos -> ... -> pos=0',
            'samples' => $samples,
        ];
    }

    /**
     * Probe Arabic text offset convention across UTF-8 bytes, Unicode codepoints, and UTF-16 code units.
     *
     * @param  list<string>  $tableNames
     * @return array<string, mixed>
     */
    private function probeOffsetConvention(SQLite3 $db, array $tableNames, int $sampleLimit): array
    {
        if (! in_array('hadiths', $tableNames, true)) {
            return [
                'detected' => 'unknown',
                'reason' => 'Table [hadiths] not present.',
                'scores' => [],
                'samples' => [],
            ];
        }

        $stmt = $db->prepare(
            'SELECT id, nass, matn_start, matn_end
             FROM hadiths
             WHERE matn_start IS NOT NULL AND matn_end IS NOT NULL
               AND matn_start > 0 AND matn_end > matn_start
               AND LENGTH(nass) > 40
             LIMIT :limit'
        );

        if ($stmt === false) {
            return ['detected' => 'unknown', 'reason' => 'Failed to prepare offset probe.', 'scores' => [], 'samples' => []];
        }

        $stmt->bindValue(':limit', $sampleLimit, SQLITE3_INTEGER);
        $result = $stmt->execute();
        if ($result === false) {
            return ['detected' => 'unknown', 'reason' => 'Failed to execute offset probe.', 'scores' => [], 'samples' => []];
        }

        $scores = [
            'utf8_bytes' => ['valid_utf8' => 0, 'in_bounds' => 0, 'clean_boundaries' => 0],
            'unicode_codepoints' => ['valid_utf8' => 0, 'in_bounds' => 0, 'clean_boundaries' => 0],
            'utf16_code_units' => ['valid_utf8' => 0, 'in_bounds' => 0, 'clean_boundaries' => 0],
        ];
        $samples = [];

        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $text = (string) $row['nass'];
            $start = (int) $row['matn_start'];
            $end = (int) $row['matn_end'];

            $byteLen = strlen($text);
            $cpLen = mb_strlen($text, 'UTF-8');
            $utf16 = mb_convert_encoding($text, 'UTF-16LE', 'UTF-8');
            $utf16Len = intdiv(strlen($utf16), 2);

            $byteSlice = $this->evaluateByteSlice($text, $start, $end, $byteLen);
            $cpSlice = $this->evaluateCodepointSlice($text, $start, $end, $cpLen);
            $utf16Slice = $this->evaluateUtf16Slice($utf16, $start, $end, $utf16Len);

            foreach (['utf8_bytes' => $byteSlice, 'unicode_codepoints' => $cpSlice, 'utf16_code_units' => $utf16Slice] as $unit => $eval) {
                if ($eval['in_bounds']) {
                    $scores[$unit]['in_bounds']++;
                }
                if ($eval['valid_utf8']) {
                    $scores[$unit]['valid_utf8']++;
                }
                if ($eval['clean_boundaries']) {
                    $scores[$unit]['clean_boundaries']++;
                }
            }

            if (count($samples) < 5) {
                $samples[] = [
                    'hadith_id' => (int) $row['id'],
                    'start' => $start,
                    'end' => $end,
                    'byte_len' => $byteLen,
                    'codepoint_len' => $cpLen,
                    'utf16_len' => $utf16Len,
                    'utf8_bytes_preview' => $byteSlice['preview'],
                    'unicode_codepoints_preview' => $cpSlice['preview'],
                    'utf16_code_units_preview' => $utf16Slice['preview'],
                ];
            }
        }

        $detected = $this->pickWinningOffsetUnit($scores);

        return [
            'detected' => $detected,
            'sample_count' => $scores['unicode_codepoints']['in_bounds'] > 0 || $scores['utf8_bytes']['in_bounds'] > 0
                ? max($scores['utf8_bytes']['in_bounds'], $scores['unicode_codepoints']['in_bounds'], $scores['utf16_code_units']['in_bounds'])
                : 0,
            'scores' => $scores,
            'samples' => $samples,
        ];
    }

    /**
     * @return array{in_bounds: bool, valid_utf8: bool, clean_boundaries: bool, preview: string}
     */
    private function evaluateByteSlice(string $text, int $start, int $end, int $byteLen): array
    {
        if ($start < 0 || $end > $byteLen || $start >= $end) {
            return ['in_bounds' => false, 'valid_utf8' => false, 'clean_boundaries' => false, 'preview' => ''];
        }

        $slice = substr($text, $start, $end - $start);
        $validUtf8 = mb_check_encoding($slice, 'UTF-8');
        $clean = $validUtf8 && $this->hasCleanTextBoundaries($text, $start, $end, 'bytes');

        return [
            'in_bounds' => true,
            'valid_utf8' => $validUtf8,
            'clean_boundaries' => $clean,
            'preview' => $validUtf8 ? mb_substr($slice, 0, 60, 'UTF-8') : '<invalid-utf8>',
        ];
    }

    /**
     * @return array{in_bounds: bool, valid_utf8: bool, clean_boundaries: bool, preview: string}
     */
    private function evaluateCodepointSlice(string $text, int $start, int $end, int $cpLen): array
    {
        if ($start < 0 || $end > $cpLen || $start >= $end) {
            return ['in_bounds' => false, 'valid_utf8' => false, 'clean_boundaries' => false, 'preview' => ''];
        }

        $slice = mb_substr($text, $start, $end - $start, 'UTF-8');
        $clean = $this->hasCleanTextBoundaries($text, $start, $end, 'codepoints');

        return [
            'in_bounds' => true,
            'valid_utf8' => true,
            'clean_boundaries' => $clean,
            'preview' => mb_substr($slice, 0, 60, 'UTF-8'),
        ];
    }

    /**
     * @return array{in_bounds: bool, valid_utf8: bool, clean_boundaries: bool, preview: string}
     */
    private function evaluateUtf16Slice(string $utf16, int $start, int $end, int $utf16Len): array
    {
        if ($start < 0 || $end > $utf16Len || $start >= $end) {
            return ['in_bounds' => false, 'valid_utf8' => false, 'clean_boundaries' => false, 'preview' => ''];
        }

        $raw = substr($utf16, $start * 2, ($end - $start) * 2);
        $slice = mb_convert_encoding($raw, 'UTF-8', 'UTF-16LE');
        $validUtf8 = mb_check_encoding($slice, 'UTF-8');

        $beforeRaw = $start > 0 ? substr($utf16, ($start - 1) * 2, 2) : '';
        $beforeChar = $beforeRaw !== '' ? mb_convert_encoding($beforeRaw, 'UTF-8', 'UTF-16LE') : '';
        $firstChar = mb_substr($slice, 0, 1, 'UTF-8');

        $clean = $validUtf8 && ($start === 0 || $this->isBoundaryChar($beforeChar) || $this->isBoundaryChar($firstChar));

        return [
            'in_bounds' => true,
            'valid_utf8' => $validUtf8,
            'clean_boundaries' => $clean,
            'preview' => $validUtf8 ? mb_substr($slice, 0, 60, 'UTF-8') : '<invalid-utf8>',
        ];
    }

    private function hasCleanTextBoundaries(string $text, int $start, int $end, string $mode): bool
    {
        if ($mode === 'bytes') {
            $before = $start > 0 ? substr($text, max(0, $start - 2), min(2, $start)) : '';
            $first = substr($text, $start, 2);
            $after = $end < strlen($text) ? substr($text, $end, 2) : '';

            $beforeChar = mb_check_encoding($before, 'UTF-8') ? mb_substr($before, -1, 1, 'UTF-8') : '';
            $firstChar = mb_check_encoding($first, 'UTF-8') ? mb_substr($first, 0, 1, 'UTF-8') : '';
            $afterChar = mb_check_encoding($after, 'UTF-8') ? mb_substr($after, 0, 1, 'UTF-8') : '';

            $startOk = $start === 0 || $this->isBoundaryChar($beforeChar) || $this->isBoundaryChar($firstChar);
            $endOk = $end === strlen($text) || $this->isBoundaryChar($afterChar);

            return $startOk && $endOk;
        }

        $cpLen = mb_strlen($text, 'UTF-8');
        $beforeChar = $start > 0 ? mb_substr($text, $start - 1, 1, 'UTF-8') : '';
        $firstChar = mb_substr($text, $start, 1, 'UTF-8');
        $afterChar = $end < $cpLen ? mb_substr($text, $end, 1, 'UTF-8') : '';

        $startOk = $start === 0 || $this->isBoundaryChar($beforeChar) || $this->isBoundaryChar($firstChar);
        $endOk = $end === $cpLen || $this->isBoundaryChar($afterChar);

        return $startOk && $endOk;
    }

    private function isBoundaryChar(string $char): bool
    {
        if ($char === '') {
            return true;
        }

        return preg_match('/^[\s\p{P}"\'«»():،؛.\-\[\]{}]$/u', $char) === 1;
    }

    /**
     * @param  array<string, array{valid_utf8: int, in_bounds: int, clean_boundaries: int}>  $scores
     */
    private function pickWinningOffsetUnit(array $scores): string
    {
        // Note: Arabic BMP characters have identical unicode_codepoints and utf16_code_units lengths,
        // so prefer unicode_codepoints on tie (standard Python/SQLite LENGTH() convention).
        $order = ['unicode_codepoints', 'utf16_code_units', 'utf8_bytes'];
        $bestUnit = 'unknown';
        $bestRank = -1;

        foreach ($order as $unit) {
            $s = $scores[$unit];
            if ($s['in_bounds'] === 0) {
                continue;
            }

            $rank = ($s['valid_utf8'] * 1000) + ($s['clean_boundaries'] * 100) + $s['in_bounds'];
            if ($rank > $bestRank) {
                $bestRank = $rank;
                $bestUnit = $unit;
            }
        }

        return $bestUnit;
    }

    /**
     * @param  list<array<string, mixed>>  $tables
     * @return array<string, mixed>
     */
    private function compareDataReport(array $tables, ?string $dataReportPath): array
    {
        if ($dataReportPath === null || $dataReportPath === '' || ! is_file($dataReportPath)) {
            return [
                'compared' => false,
                'report_path' => $dataReportPath,
                'mismatches' => [],
            ];
        }

        $content = file_get_contents($dataReportPath);
        if ($content === false) {
            return ['compared' => false, 'report_path' => $dataReportPath, 'mismatches' => []];
        }

        $actualCounts = [];
        foreach ($tables as $t) {
            $actualCounts[(string) $t['name']] = (int) $t['row_count'];
        }

        $declaredCounts = [];
        $inRowCounts = false;
        foreach (preg_split('/\r?\n/', $content) ?: [] as $line) {
            $trimmed = trim($line);
            if (str_starts_with($trimmed, '## ')) {
                $inRowCounts = ($trimmed === '## Row counts');

                continue;
            }

            if ($inRowCounts && preg_match('/^-\s+([a-zA-Z0-9_]+):\s+([\d,]+)$/', $trimmed, $m) === 1) {
                $declaredCounts[$m[1]] = (int) str_replace(',', '', $m[2]);
            }
        }

        $mismatches = [];
        foreach ($declaredCounts as $table => $declared) {
            $actual = $actualCounts[$table] ?? null;
            if ($actual !== $declared) {
                $mismatches[$table] = [
                    'declared' => $declared,
                    'actual' => $actual,
                ];
            }
        }

        return [
            'compared' => true,
            'report_path' => $dataReportPath,
            'declared_table_count' => count($declaredCounts),
            'mismatches' => $mismatches,
        ];
    }

    private function namesOverlap(string $a, string $b): bool
    {
        $tokensA = $this->tokenizeArabicName($a);
        $tokensB = $this->tokenizeArabicName($b);

        if ($tokensA === [] || $tokensB === []) {
            return false;
        }

        $common = array_intersect($tokensA, $tokensB);

        return count($common) >= 1;
    }

    /**
     * @return list<string>
     */
    private function tokenizeArabicName(string $name): array
    {
        $clean = preg_replace('/[\x{064B}-\x{065F}\x{0670}]/u', '', $name) ?? $name;
        $parts = preg_split('/\s+/u', trim($clean)) ?: [];
        $stop = ['بن', 'ابن', 'أبو', 'أبي', 'عبد', 'الله', 'الدين'];

        $tokens = [];
        foreach ($parts as $p) {
            $p = trim($p, " \t\n\r\0\x0B()،.");
            if (mb_strlen($p, 'UTF-8') >= 3 && ! in_array($p, $stop, true)) {
                $tokens[] = $p;
            }
        }

        return array_values(array_unique($tokens));
    }

    private function quoteIdentifier(string $identifier): string
    {
        return '"'.str_replace('"', '""', $identifier).'"';
    }
}
