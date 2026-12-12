<?php

declare(strict_types=1);

namespace App\Console\Commands\Import;

use App\Models\ImportIssue;
use App\Models\ImportRun;
use App\Models\RawRecord;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class AuditImportCommand extends Command
{
    protected $signature = 'ehadis:import:audit
        {--run-id= : Specific import_runs.id to audit (defaults to latest run)}
        {--json : Output raw JSON report}';

    protected $description = 'Audit import reconciliation, 4-category §4.1.1 counters, raw_records, import_mappings, and quarantine issues';

    public function handle(): int
    {
        $runIdOpt = $this->option('run-id');
        /** @var ImportRun|null $run */
        $run = is_string($runIdOpt) && ctype_digit($runIdOpt)
            ? ImportRun::query()->with('sourceVersion')->find((int) $runIdOpt)
            : ImportRun::query()->with('sourceVersion')->orderByDesc('id')->first();

        if (! $run instanceof ImportRun) {
            $this->error('No import_runs record found.');

            return self::FAILURE;
        }

        $sourceVersion = $run->sourceVersion;
        $rawCount = RawRecord::query()->where('source_version_id', $run->source_version_id)->count();
        $mappingCounts = array_map(
            static fn (object $row): array => [
                'source_table' => (string) $row->source_table,
                'target_type' => (string) $row->target_type,
                'count' => (int) $row->cnt,
            ],
            DB::connection('pgsql_direct')->select(
                'SELECT source_table, target_type, COUNT(*) AS cnt FROM import_mappings WHERE source_id = ? GROUP BY source_table, target_type',
                [$sourceVersion->source_id]
            )
        );

        $issuesByCode = array_map(
            static fn (object $row): array => [
                'code' => (string) $row->code,
                'severity' => (string) $row->severity,
                'state' => (string) $row->state,
                'count' => (int) $row->cnt,
            ],
            DB::connection('pgsql_direct')->select(
                'SELECT code, severity, state, COUNT(*) AS cnt FROM import_issues WHERE run_id = ? GROUP BY code, severity, state',
                [$run->id]
            )
        );

        $report = [
            'run_id' => $run->id,
            'source_version_id' => $run->source_version_id,
            'state' => $run->state,
            'raw_records_count' => $rawCount,
            'mappings' => $mappingCounts,
            'step_counters' => $run->counters_json,
            'quarantine_issues' => $issuesByCode,
            'total_open_issues' => ImportIssue::query()->where('run_id', $run->id)->where('state', 'open')->count(),
        ];

        $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}');

        return self::SUCCESS;
    }
}
