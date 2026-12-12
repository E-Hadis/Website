<?php

declare(strict_types=1);

namespace App\Support\Outbox;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class OutboxTriggerInstaller
{
    /** @var list<string> */
    public const LOOP_FORBIDDEN_TABLES = [
        'raw_records',
        'import_runs',
        'import_issues',
        'import_mappings',
        'source_versions',
        'audit_events',
        'outbox_events',
        'outbox_sink_states',
        'projection_jobs',
        'projection_dependencies',
        'read_model_snapshots',
        'read_model_heads',
        'users',
        'roles',
        'user_roles',
        'admin_mfa_secrets',
        'password_reset_tokens',
        'cache',
        'jobs',
        'failed_jobs',
        'job_batches',
        'person_identity_candidates',
    ];

    public static function install(string $table, string $aggregateType, string $aggregateIdColumn = 'id'): void
    {
        if (in_array($table, self::LOOP_FORBIDDEN_TABLES, true)) {
            throw new InvalidArgumentException("Refusing to attach public outbox trigger to forbidden/loop table '{$table}'.");
        }

        if (preg_match('/^[a-z][a-z0-9_]*$/', $table) !== 1 || preg_match('/^[a-z][a-z0-9_]*$/', $aggregateIdColumn) !== 1) {
            throw new InvalidArgumentException("Invalid SQL identifier for outbox trigger: {$table}.{$aggregateIdColumn}");
        }

        self::uninstall($table);

        $escapedAggType = str_replace("'", "''", $aggregateType);
        $escapedIdCol = str_replace("'", "''", $aggregateIdColumn);

        DB::unprepared(<<<SQL
CREATE TRIGGER {$table}_outbox_insert_trg
AFTER INSERT ON {$table}
REFERENCING NEW TABLE AS new_rows
FOR EACH STATEMENT
EXECUTE FUNCTION ehadis_capture_outbox_insert('{$escapedAggType}', '{$escapedIdCol}');

CREATE TRIGGER {$table}_outbox_update_trg
AFTER UPDATE ON {$table}
REFERENCING OLD TABLE AS old_rows NEW TABLE AS new_rows
FOR EACH STATEMENT
EXECUTE FUNCTION ehadis_capture_outbox_update('{$escapedAggType}', '{$escapedIdCol}');

CREATE TRIGGER {$table}_outbox_delete_trg
AFTER DELETE ON {$table}
REFERENCING OLD TABLE AS old_rows
FOR EACH STATEMENT
EXECUTE FUNCTION ehadis_capture_outbox_delete('{$escapedAggType}', '{$escapedIdCol}');
SQL);
    }

    public static function uninstall(string $table): void
    {
        if (preg_match('/^[a-z][a-z0-9_]*$/', $table) !== 1) {
            throw new InvalidArgumentException("Invalid table identifier: {$table}");
        }

        DB::unprepared(<<<SQL
DROP TRIGGER IF EXISTS {$table}_outbox_insert_trg ON {$table};
DROP TRIGGER IF EXISTS {$table}_outbox_update_trg ON {$table};
DROP TRIGGER IF EXISTS {$table}_outbox_delete_trg ON {$table};
SQL);
    }
}
