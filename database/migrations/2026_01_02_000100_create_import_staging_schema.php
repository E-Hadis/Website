<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::connection('pgsql_direct')->statement('CREATE SCHEMA IF NOT EXISTS staging');

        DB::connection('pgsql_direct')->statement(<<<'SQL'
            CREATE UNLOGGED TABLE IF NOT EXISTS staging.import_batches (
                id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                run_id BIGINT NOT NULL,
                step_code VARCHAR(64) NOT NULL,
                chunk_no INTEGER NOT NULL CHECK (chunk_no >= 0),
                source_key VARCHAR(255) NOT NULL,
                payload JSONB NOT NULL,
                payload_sha256 CHAR(64) NOT NULL,
                created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
            )
        SQL);

        DB::connection('pgsql_direct')->statement(
            'CREATE INDEX IF NOT EXISTS import_batches_run_step_chunk_idx ON staging.import_batches (run_id, step_code, chunk_no)'
        );
    }

    public function down(): void
    {
        DB::connection('pgsql_direct')->statement('DROP SCHEMA IF EXISTS staging CASCADE');
    }
};
