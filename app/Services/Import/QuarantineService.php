<?php

declare(strict_types=1);

namespace App\Services\Import;

use Illuminate\Support\Facades\DB;

class QuarantineService
{
    public const CATEGORY_MISSING_OPTIONAL = 'missing_optional';

    public const CATEGORY_UNRESOLVED_IDENTITY = 'unresolved_identity';

    public const CATEGORY_INVALID_REQUIRED = 'invalid_required';

    public const CATEGORY_RIGHTS_BLOCKED = 'rights_blocked';

    /**
     * Record a quarantined row (invalid_required or rights_blocked) in import_issues.
     *
     * @param  array<string, mixed>  $details
     */
    public function quarantine(
        int $runId,
        ?int $rawRecordId,
        string $category,
        string $code,
        array $details = [],
    ): void {
        $payload = array_merge(['category' => $category], $details);

        DB::connection('pgsql_direct')->table('import_issues')->insert([
            'run_id' => $runId,
            'raw_record_id' => $rawRecordId,
            'code' => $code,
            'severity' => 'quarantine',
            'details_json' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'state' => 'open',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Batch-insert quarantined issues for a chunk.
     *
     * @param  list<array{raw_record_id: ?int, category: string, code: string, details: array<string, mixed>}>  $issues
     */
    public function quarantineBatch(int $runId, array $issues): int
    {
        if ($issues === []) {
            return 0;
        }

        $now = now();
        $records = [];

        foreach ($issues as $issue) {
            $payload = array_merge(['category' => $issue['category']], $issue['details']);
            $records[] = [
                'run_id' => $runId,
                'raw_record_id' => $issue['raw_record_id'],
                'code' => $issue['code'],
                'severity' => 'quarantine',
                'details_json' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                'state' => 'open',
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        DB::connection('pgsql_direct')->table('import_issues')->insert($records);

        return count($records);
    }
}
