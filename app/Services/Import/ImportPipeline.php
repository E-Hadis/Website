<?php

declare(strict_types=1);

namespace App\Services\Import;

use App\Models\ImportRun;
use App\Models\SourceVersion;
use App\Services\AuditService;
use App\Services\Import\Contracts\ImportStepMapper;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use SQLite3;
use Throwable;

class ImportPipeline
{
    /**
     * Deterministic §8 step execution order.
     *
     * @var list<string>
     */
    public const CANONICAL_STEP_ORDER = [
        'books',
        'rawis',
        'alems',
        'persons',
        'hadiths',
        'isnad',
        'meaning_groups',
        'gradings',
        'topics',
        'evaluations',
        'hadith_ayas',
    ];

    /** @var array<string, ImportStepMapper> */
    private array $mappers = [];

    public function __construct(
        private readonly StagingCopier $copier,
        private readonly QuarantineService $quarantine,
        private readonly EnrichmentPolicy $enrichment,
        private readonly ArabicOffsetValidator $offsetValidator,
        private readonly AuditService $audit,
    ) {}

    public function registerMapper(ImportStepMapper $mapper): void
    {
        $this->mappers[$mapper->stepCode()] = $mapper;
    }

    /**
     * @return list<string>
     */
    public function registeredSteps(): array
    {
        $ordered = [];
        foreach (self::CANONICAL_STEP_ORDER as $code) {
            if (isset($this->mappers[$code])) {
                $ordered[] = $code;
            }
        }

        foreach (array_keys($this->mappers) as $code) {
            if (! in_array($code, $ordered, true)) {
                $ordered[] = $code;
            }
        }

        return $ordered;
    }

    /**
     * Run the registered mappers against a read-only SQLite source with COPY staging,
     * per-chunk transactions, checkpointing, --resume, and quarantine isolation.
     *
     * @param  array{
     *     step?: ?string,
     *     chunk_size?: int,
     *     limit?: ?int,
     *     resume?: bool,
     *     on_after_staging?: ?callable
     * }  $options
     * @return array<string, mixed>
     */
    public function execute(SourceVersion $sourceVersion, string $sqlitePath, array $options = []): array
    {
        if (! is_file($sqlitePath) || ! is_readable($sqlitePath)) {
            throw new RuntimeException("SQLite source file not readable: [{$sqlitePath}].");
        }

        $chunkSize = max(1, (int) ($options['chunk_size'] ?? config('imports.default_chunk_size', 2000)));
        $rawLimit = $options['limit'] ?? null;
        $rowLimit = ($rawLimit !== null && $rawLimit > 0) ? $rawLimit : null;
        $resume = (bool) ($options['resume'] ?? false);
        $rawStep = $options['step'] ?? null;
        $singleStep = ($rawStep !== null && $rawStep !== '') ? $rawStep : null;
        $onAfterStaging = $options['on_after_staging'] ?? null;

        $stepsToRun = $this->resolveStepsToRun($singleStep);
        if ($stepsToRun === []) {
            throw new RuntimeException('No import step mappers registered to run.');
        }

        $run = $this->resolveOrCreateRun($sourceVersion, $resume);

        /** @var array<string, mixed> $checkpoint */
        $checkpoint = is_array($run->checkpoint_json) ? $run->checkpoint_json : [
            'completed_steps' => [],
            'steps' => [],
        ];
        /** @var array<string, array<string, int>> $counters */
        $counters = $run->counters_json;

        $offsetConvention = (string) ($sourceVersion->manifest_json['offset_convention']['detected']
            ?? ArabicOffsetValidator::UNIT_CODEPOINTS);

        $db = new SQLite3($sqlitePath, SQLITE3_OPEN_READONLY);

        try {
            $db->busyTimeout(5000);

            foreach ($stepsToRun as $stepCode) {
                /** @var list<string> $completedSteps */
                $completedSteps = is_array($checkpoint['completed_steps'] ?? null) ? $checkpoint['completed_steps'] : [];
                if ($resume && in_array($stepCode, $completedSteps, true)) {
                    continue;
                }

                $mapper = $this->mappers[$stepCode];
                $stepState = is_array($checkpoint['steps'][$stepCode] ?? null)
                    ? $checkpoint['steps'][$stepCode]
                    : ['last_source_key' => null, 'chunk_no' => 0, 'processed' => 0];

                $afterKey = is_string($stepState['last_source_key'] ?? null) ? $stepState['last_source_key'] : null;
                $chunkNo = (int) ($stepState['chunk_no'] ?? 0);
                $processedInStep = (int) ($stepState['processed'] ?? 0);

                if (! isset($counters[$stepCode])) {
                    $counters[$stepCode] = $this->emptyStepCounters();
                }

                while (true) {
                    $remaining = $rowLimit !== null ? ($rowLimit - $processedInStep) : $chunkSize;
                    if ($remaining <= 0) {
                        break;
                    }

                    $fetchLimit = min($chunkSize, $remaining);
                    $chunkRows = $mapper->fetchChunk($db, $afterKey, $fetchLimit);
                    if ($chunkRows === []) {
                        break;
                    }

                    $nextChunkNo = $chunkNo + 1;

                    // 1. COPY to UNLOGGED staging table OUTSIDE canonical write (0 outbox events).
                    $staged = $this->copier->copyBatch($run->id, $stepCode, $nextChunkNo, $chunkRows);

                    if (is_callable($onAfterStaging)) {
                        $onAfterStaging($run->id, $stepCode, $nextChunkNo, count($staged));
                    }

                    // 2. Single atomic transaction on pgsql_direct: raw_records + canonical merge + quarantine + checkpoint.
                    $lastKeyInChunk = $staged[count($staged) - 1]['source_key'];

                    DB::connection('pgsql_direct')->transaction(function () use (
                        $run,
                        $sourceVersion,
                        $mapper,
                        $stepCode,
                        $nextChunkNo,
                        $staged,
                        $offsetConvention,
                        $lastKeyInChunk,
                        &$checkpoint,
                        &$counters,
                        &$processedInStep
                    ): void {
                        DB::connection('pgsql_direct')->statement('SET LOCAL synchronous_commit = off');

                        $rawMap = $this->copier->upsertRawRecordsFromStaging(
                            sourceVersionId: $sourceVersion->id,
                            runId: $run->id,
                            stepCode: $stepCode,
                            chunkNo: $nextChunkNo,
                            sourceTable: $mapper->sourceTable(),
                        );

                        $enrichedRows = [];
                        foreach ($staged as $row) {
                            $rawMeta = $rawMap[$row['source_key']] ?? null;
                            if ($rawMeta === null) {
                                throw new RuntimeException("Missing raw_records mapping for source_key [{$row['source_key']}].");
                            }

                            $enrichedRows[] = [
                                'source_key' => $row['source_key'],
                                'payload' => $row['payload'],
                                'payload_sha256' => $row['payload_sha256'],
                                'raw_record_id' => $rawMeta['id'],
                                'raw_changed' => $rawMeta['changed'],
                            ];
                        }

                        $context = new StepContext(
                            run: $run,
                            sourceVersion: $sourceVersion,
                            sourceId: $sourceVersion->source_id,
                            stepCode: $stepCode,
                            chunkNo: $nextChunkNo,
                            enrichment: $this->enrichment,
                            offsetValidator: $this->offsetValidator,
                            offsetConvention: $offsetConvention,
                        );

                        $stepResult = $mapper->processChunk($context, $enrichedRows);

                        if ($stepResult->quarantineIssues !== []) {
                            $this->quarantine->quarantineBatch($run->id, $stepResult->quarantineIssues);
                        }

                        $counters[$stepCode]['source_count'] += count($staged);
                        $counters[$stepCode]['inserted'] += $stepResult->inserted;
                        $counters[$stepCode]['updated'] += $stepResult->updated;
                        $counters[$stepCode]['unchanged'] += $stepResult->unchanged;
                        $counters[$stepCode]['quarantined'] += $stepResult->quarantinedCount();
                        $counters[$stepCode]['missing_optional'] += $stepResult->missingOptional;
                        $counters[$stepCode]['unresolved_identity'] += $stepResult->unresolvedIdentity;
                        $counters[$stepCode]['invalid_required'] += $stepResult->invalidRequired;
                        $counters[$stepCode]['rights_blocked'] += $stepResult->rightsBlocked;

                        $processedInStep += count($staged);

                        $checkpoint['last_step'] = $stepCode;
                        $checkpoint['steps'][$stepCode] = [
                            'last_source_key' => $lastKeyInChunk,
                            'chunk_no' => $nextChunkNo,
                            'processed' => $processedInStep,
                        ];

                        $run->forceFill([
                            'checkpoint_json' => $checkpoint,
                            'counters_json' => $counters,
                        ])->save();
                    });

                    $this->copier->clearChunk($run->id, $stepCode, $nextChunkNo);

                    $afterKey = $lastKeyInChunk;
                    $chunkNo = $nextChunkNo;
                }

                $completedSteps[] = $stepCode;
                $checkpoint['completed_steps'] = array_values(array_unique($completedSteps));
                $run->forceFill(['checkpoint_json' => $checkpoint])->save();
            }

            $hasQuarantine = false;
            foreach ($counters as $c) {
                if (($c['quarantined'] ?? 0) > 0) {
                    $hasQuarantine = true;
                    break;
                }
            }

            $finalState = $hasQuarantine ? 'completed_with_issues' : 'completed';
            $run->forceFill([
                'state' => $finalState,
                'finished_at' => now(),
                'error_summary' => null,
                'counters_json' => $counters,
            ])->save();

            $this->audit->record(
                actorType: 'cli',
                actorUserId: null,
                action: 'import.run.'.$finalState,
                targetType: 'import_run',
                targetId: $run->id,
                metadata: [
                    'source_version_id' => $sourceVersion->id,
                    'steps' => $stepsToRun,
                    'counters' => $counters,
                ],
            );

            $report = [
                'run_id' => $run->id,
                'source_version_id' => $sourceVersion->id,
                'state' => $finalState,
                'steps' => $counters,
                'memory_peak_mb' => round(memory_get_peak_usage(true) / (1024 * 1024), 2),
            ];

            $this->writeRunLog($run->id, $report);

            return $report;
        } catch (Throwable $e) {
            $run->forceFill([
                'state' => 'failed',
                'error_summary' => mb_substr($e->getMessage(), 0, 2000, 'UTF-8'),
            ])->save();

            $this->copier->clearRun($run->id);

            $this->audit->record(
                actorType: 'cli',
                actorUserId: null,
                action: 'import.run.failed',
                targetType: 'import_run',
                targetId: $run->id,
                reason: mb_substr($e->getMessage(), 0, 500, 'UTF-8'),
                metadata: ['source_version_id' => $sourceVersion->id],
            );

            throw $e;
        } finally {
            $db->close();
        }
    }

    /**
     * @return list<string>
     */
    private function resolveStepsToRun(?string $singleStep): array
    {
        if ($singleStep === null) {
            return $this->registeredSteps();
        }

        if (! isset($this->mappers[$singleStep])) {
            throw new RuntimeException("Import step [{$singleStep}] is not registered.");
        }

        return [$singleStep];
    }

    private function resolveOrCreateRun(SourceVersion $sourceVersion, bool $resume): ImportRun
    {
        if ($resume) {
            /** @var ImportRun|null $existing */
            $existing = ImportRun::query()
                ->where('source_version_id', $sourceVersion->id)
                ->whereIn('state', ['failed', 'paused', 'running'])
                ->orderByDesc('id')
                ->first();

            if ($existing instanceof ImportRun) {
                $existing->setConnection('pgsql_direct');
                $existing->forceFill(['state' => 'running', 'error_summary' => null])->save();

                return $existing;
            }
        }

        /** @var ImportRun $run */
        $run = ImportRun::on('pgsql_direct')->create([
            'source_version_id' => $sourceVersion->id,
            'state' => 'running',
            'checkpoint_json' => ['completed_steps' => [], 'steps' => []],
            'counters_json' => [],
            'started_at' => now(),
        ]);

        $run->setConnection('pgsql_direct');

        return $run;
    }

    /**
     * @return array<string, int>
     */
    private function emptyStepCounters(): array
    {
        return [
            'source_count' => 0,
            'inserted' => 0,
            'updated' => 0,
            'unchanged' => 0,
            'quarantined' => 0,
            'missing_optional' => 0,
            'unresolved_identity' => 0,
            'invalid_required' => 0,
            'rights_blocked' => 0,
        ];
    }

    /**
     * @param  array<string, mixed>  $report
     */
    private function writeRunLog(int $runId, array $report): void
    {
        $logPath = storage_path("logs/import-run-{$runId}.log");
        @file_put_contents(
            $logPath,
            json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n"
        );
    }
}
