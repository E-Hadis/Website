<?php

declare(strict_types=1);

namespace App\Services\Import\Mappers;

use App\Services\Import\Contracts\ImportStepMapper;
use App\Services\Import\QuarantineService;
use App\Services\Import\StepContext;
use App\Services\Import\StepResult;
use Database\Seeders\GradingAndClassificationTermsSeeder;
use Database\Seeders\TransmissionTermSeeder;
use Illuminate\Support\Facades\DB;
use SQLite3;

class HadithKgIsnadMapper implements ImportStepMapper
{
    public function stepCode(): string
    {
        return 'isnad';
    }

    public function sourceTable(): string
    {
        return 'sanads';
    }

    public function dependencies(): array
    {
        return ['hadiths', 'rawis'];
    }

    public function fetchChunk(SQLite3 $db, ?string $afterSourceKey, int $limit): array
    {
        if (! $db->querySingle("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'sanads'")) {
            return [];
        }

        $afterId = $afterSourceKey !== null ? (int) $afterSourceKey : 0;
        $stmt = $db->prepare(
            'SELECT id, hadith_id, matn_no, matn, hukum, group_id, takhrij, max_rank, length
             FROM sanads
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

        $sanads = [];
        $sanadIds = [];
        while (($r = $res->fetchArray(SQLITE3_ASSOC)) !== false) {
            $sid = (int) $r['id'];
            $sanadIds[] = $sid;
            $sanads[$sid] = [
                'id' => $sid,
                'hadith_id' => $r['hadith_id'] !== null ? (string) $r['hadith_id'] : null,
                'matn_no' => $r['matn_no'] !== null ? (int) $r['matn_no'] : null,
                'matn' => $r['matn'] !== null ? trim((string) $r['matn']) : null,
                'hukum' => $r['hukum'] !== null ? trim((string) $r['hukum']) : null,
                'group_id' => $r['group_id'] !== null ? (string) $r['group_id'] : null,
                'length' => $r['length'] !== null ? (int) $r['length'] : null,
                'nodes' => [],
            ];
        }

        if ($sanadIds !== []) {
            $inList = implode(',', $sanadIds);
            $nodeRes = $db->query("SELECT sanad_id, pos, rawi_id FROM sanad_rawis WHERE sanad_id IN ({$inList}) ORDER BY sanad_id ASC, pos ASC");
            if ($nodeRes !== false) {
                while (($nr = $nodeRes->fetchArray(SQLITE3_ASSOC)) !== false) {
                    $sid = (int) $nr['sanad_id'];
                    if (isset($sanads[$sid])) {
                        $sanads[$sid]['nodes'][] = [
                            'pos' => (int) $nr['pos'],
                            'rawi_id' => $nr['rawi_id'] !== null ? (string) $nr['rawi_id'] : null,
                        ];
                    }
                }
            }
        }

        $rows = [];
        foreach ($sanads as $sid => $payload) {
            $rows[] = [
                'source_key' => (string) $sid,
                'payload' => $payload,
            ];
        }

        return $rows;
    }

    public function processChunk(StepContext $context, array $rows): StepResult
    {
        $result = new StepResult;
        $conn = DB::connection('pgsql_direct');

        TransmissionTermSeeder::seedOnConnection('pgsql_direct');
        GradingAndClassificationTermsSeeder::seedOnConnection('pgsql_direct');

        /** @var array<string, int> $gradeTermIds */
        $gradeTermIds = [];
        foreach ($conn->table('grade_terms')->get(['id', 'code']) as $t) {
            $gradeTermIds[(string) $t->code] = (int) $t->id;
        }

        $sanadExtIds = array_column($rows, 'source_key');
        $hadithExtIds = [];
        $rawiExtIds = [];

        /** @var list<array<string, mixed>> $pendingMappings */
        $pendingMappings = [];
        /** @var list<array<string, mixed>> $pendingEdges */
        $pendingEdges = [];
        /** @var list<array<string, mixed>> $pendingGradings */
        $pendingGradings = [];

        foreach ($rows as $row) {
            $payload = $row['payload'];
            if (is_string($payload['hadith_id'] ?? null) && $payload['hadith_id'] !== '') {
                $hadithExtIds[$payload['hadith_id']] = $payload['hadith_id'];
            }
            if (is_array($payload['nodes'] ?? null)) {
                foreach ($payload['nodes'] as $n) {
                    if (is_string($n['rawi_id'] ?? null) && $n['rawi_id'] !== '') {
                        $rawiExtIds[$n['rawi_id']] = $n['rawi_id'];
                    }
                }
            }
        }

        /** @var array<string, int> $existingChains */
        $existingChains = [];
        foreach ($conn->select(
            'SELECT external_id, target_id FROM import_mappings WHERE source_id = ? AND source_table = ? AND target_type = ? AND external_id = ANY(?)',
            [$context->sourceId, 'sanads', 'isnad_chain', $this->toPgTextArray($sanadExtIds)]
        ) as $m) {
            $existingChains[(string) $m->external_id] = (int) $m->target_id;
        }

        /** @var array<string, int> $narrationMap */
        $narrationMap = [];
        if ($hadithExtIds !== []) {
            foreach ($conn->select(
                'SELECT external_id, target_id FROM import_mappings WHERE source_id = ? AND source_table = ? AND target_type = ? AND external_id = ANY(?)',
                [$context->sourceId, 'hadiths', 'narration', $this->toPgTextArray(array_values($hadithExtIds))]
            ) as $m) {
                $narrationMap[(string) $m->external_id] = (int) $m->target_id;
            }
        }

        /** @var array<string, int> $rawiPersonMap */
        $rawiPersonMap = [];
        if ($rawiExtIds !== []) {
            foreach ($conn->select(
                'SELECT external_id, target_id FROM import_mappings WHERE source_id = ? AND source_table = ? AND target_type = ? AND external_id = ANY(?)',
                [$context->sourceId, 'rawis', 'person', $this->toPgTextArray(array_values($rawiExtIds))]
            ) as $m) {
                $rawiPersonMap[(string) $m->external_id] = (int) $m->target_id;
            }
        }

        /** @var list<array<string, mixed>> $pendingMappings */
        $pendingMappings = [];
        /** @var list<array<string, mixed>> $pendingEdges */
        $pendingEdges = [];
        /** @var list<array<string, mixed>> $pendingGradings */
        $pendingGradings = [];

        foreach ($rows as $row) {
            $extId = $row['source_key'];
            $payload = $row['payload'];
            $rawRecordId = $row['raw_record_id'];

            if (isset($existingChains[$extId])) {
                $result->unchanged++;

                continue;
            }

            $hadithExtId = is_string($payload['hadith_id'] ?? null) ? $payload['hadith_id'] : null;
            $narrationId = $hadithExtId !== null ? ($narrationMap[$hadithExtId] ?? null) : null;

            if ($narrationId === null) {
                $result->addQuarantine(
                    $rawRecordId,
                    QuarantineService::CATEGORY_INVALID_REQUIRED,
                    'sanad_narration_missing',
                    ['sanad_id' => $extId, 'hadith_id' => $hadithExtId]
                );

                continue;
            }

            /** @var list<array{pos: int, rawi_id: ?string}> $rawNodes */
            $rawNodes = is_array($payload['nodes'] ?? null) ? $payload['nodes'] : [];

            // Analyze completeness: empty, cyclic_flagged (duplicate person_id in same chain), or partial (position gap).
            $completeness = 'complete';
            $hasGap = false;
            $hasCycle = false;

            if ($rawNodes === []) {
                $completeness = 'empty';
            } else {
                usort($rawNodes, static fn (array $a, array $b): int => $a['pos'] <=> $b['pos']);
                $seenPositions = [];
                $seenPersonIds = [];
                $prevPos = null;

                foreach ($rawNodes as $rn) {
                    $pos = (int) $rn['pos'];
                    if ($prevPos !== null && $pos > $prevPos + 1) {
                        $hasGap = true;
                    }
                    $seenPositions[$pos] = true;
                    $prevPos = $pos;

                    $rawiExt = $rn['rawi_id'];
                    $pid = ($rawiExt !== null && $rawiExt !== '') ? ($rawiPersonMap[$rawiExt] ?? null) : null;
                    if ($pid !== null) {
                        if (isset($seenPersonIds[$pid])) {
                            $hasCycle = true;
                        }
                        $seenPersonIds[$pid] = true;
                    }
                }

                if ($hasCycle) {
                    $completeness = 'cyclic_flagged';
                } elseif ($hasGap || ! isset($seenPositions[0])) {
                    $completeness = 'partial';
                }
            }

            $chainId = (int) $conn->table('isnad_chains')->insertGetId([
                'narration_id' => $narrationId,
                'source_chain_key' => 'sanad-'.$extId,
                'original_isnad' => null,
                'completeness' => $completeness,
                'citation_id' => null,
                'raw_record_id' => $rawRecordId,
            ]);

            $pendingMappings[] = [
                'source_id' => $context->sourceId,
                'source_table' => 'sanads',
                'external_id' => $extId,
                'target_type' => 'isnad_chain',
                'target_id' => $chainId,
                'raw_record_id' => $rawRecordId,
            ];
            if (count($pendingMappings) >= 500) {
                $conn->table('import_mappings')->insert($pendingMappings);
                $pendingMappings = [];
            }

            // Insert nodes preserving pos=0 (author) up to max_pos (companion).
            $maxPos = $rawNodes !== [] ? max(array_column($rawNodes, 'pos')) : 0;
            /** @var array<int, list<int>> $posToNodeIds */
            $posToNodeIds = [];
            /** @var array<int, int> $posOccurrence */
            $posOccurrence = [];

            foreach ($rawNodes as $rn) {
                $pos = (int) $rn['pos'];
                $posOccurrence[$pos] = ($posOccurrence[$pos] ?? 0) + 1;
                $rawiExt = $rn['rawi_id'];
                $personId = ($rawiExt !== null && $rawiExt !== '') ? ($rawiPersonMap[$rawiExt] ?? null) : null;

                if ($personId === null && $rawiExt !== null && $rawiExt !== '') {
                    $result->unresolvedIdentity++;
                }

                $role = match (true) {
                    $personId === null => 'unknown',
                    $pos === 0 => 'author',
                    $pos === $maxPos && $maxPos > 0 => 'companion',
                    default => 'narrator',
                };

                $nodeId = (int) $conn->table('isnad_nodes')->insertGetId([
                    'chain_id' => $chainId,
                    'position' => $pos,
                    'occurrence' => $posOccurrence[$pos],
                    'person_id' => $personId,
                    'original_name' => $personId === null && $rawiExt !== null ? 'rawi#'.$rawiExt : null,
                    'node_role' => $role,
                    'raw_record_id' => $rawRecordId,
                ]);

                $posToNodeIds[$pos][] = $nodeId;
            }

            // Build canonical directed edges ONLY between consecutive positions (pos=k -> pos=k-1, companion -> ... -> author).
            // Never fabricate edges across position gaps (§2.1, §4.1.1).
            $sortedPositions = array_keys($posToNodeIds);
            rsort($sortedPositions);
            foreach ($sortedPositions as $pos) {
                $targetPos = $pos - 1;
                if ($targetPos < 0 || ! isset($posToNodeIds[$targetPos])) {
                    continue;
                }
                foreach ($posToNodeIds[$pos] as $fromNodeId) {
                    foreach ($posToNodeIds[$targetPos] as $toNodeId) {
                        if ($fromNodeId === $toNodeId) {
                            continue;
                        }
                        $pendingEdges[] = [
                            'chain_id' => $chainId,
                            'from_node_id' => $fromNodeId,
                            'to_node_id' => $toNodeId,
                            'transmission_term_id' => null,
                            'original_phrase' => null,
                            'evidence' => 'hadith-kg:sanad_rawis',
                        ];
                        if (count($pendingEdges) >= 1000) {
                            $conn->table('isnad_edges')->insert($pendingEdges);
                            $pendingEdges = [];
                        }
                    }
                }
            }

            // Record chain-level grading if sanads.matn is present (§2.1, TASK-0207/0301).
            $matnGrade = is_string($payload['matn'] ?? null) ? trim($payload['matn']) : '';
            $hukumReasoning = is_string($payload['hukum'] ?? null) ? trim($payload['hukum']) : null;
            if ($matnGrade !== '') {
                $gradeCode = GradingMapper::normalizeGradeCode($matnGrade);
                $gradeTermId = $gradeTermIds[$gradeCode] ?? $gradeTermIds['other'];

                $pendingGradings[] = [
                    'hadith_id' => null,
                    'narration_id' => null,
                    'hadith_text_id' => null,
                    'chain_id' => $chainId,
                    'scholar_id' => null,
                    'grade_term_id' => $gradeTermId,
                    'original_statement' => $matnGrade,
                    'reasoning' => $hukumReasoning !== '' ? $hukumReasoning : null,
                    'citation_id' => null,
                    'raw_record_id' => $rawRecordId,
                    'review_state' => 'imported_unverified_citation',
                ];
                if (count($pendingGradings) >= 500) {
                    $conn->table('hadith_gradings')->insert($pendingGradings);
                    $pendingGradings = [];
                }
            }

            $result->inserted++;
        }

        if ($pendingMappings !== []) {
            $conn->table('import_mappings')->insert($pendingMappings);
        }
        if ($pendingEdges !== []) {
            $conn->table('isnad_edges')->insert($pendingEdges);
        }
        if ($pendingGradings !== []) {
            $conn->table('hadith_gradings')->insert($pendingGradings);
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
