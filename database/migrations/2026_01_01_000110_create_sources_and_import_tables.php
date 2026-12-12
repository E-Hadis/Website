<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('data_sources', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->string('key', 64)->unique();
            $table->text('name');
            $table->text('provider')->nullable();
            $table->text('url')->nullable();
            $table->foreignId('license_id')
                ->nullable()
                ->constrained('licenses')
                ->restrictOnDelete();
            $table->string('trust_status', 32)->default('pending_review');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->index('license_id');
            $table->index('trust_status');
        });

        DB::statement(
            "ALTER TABLE data_sources ADD CONSTRAINT data_sources_trust_status_check CHECK (trust_status IN ('pending_review', 'approved', 'restricted', 'rejected'))"
        );

        Schema::create('source_versions', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('source_id')
                ->constrained('data_sources')
                ->restrictOnDelete();
            $table->string('external_version', 128);
            $table->char('sha256', 64);
            $table->timestampTz('retrieved_at');
            $table->text('raw_uri')->nullable();
            $table->jsonb('manifest_json')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['source_id', 'sha256']);
        });

        DB::statement(
            'CREATE INDEX source_versions_source_id_retrieved_at_idx ON source_versions (source_id, retrieved_at DESC)'
        );

        Schema::create('import_runs', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('source_version_id')
                ->constrained('source_versions')
                ->restrictOnDelete();
            $table->jsonb('checkpoint_json')->nullable();
            $table->string('state', 32);
            $table->jsonb('counters_json')->default(DB::raw("'{}'::jsonb"));
            $table->text('error_summary')->nullable();
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('finished_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->index(['source_version_id', 'state']);
        });

        DB::statement(
            "ALTER TABLE import_runs ADD CONSTRAINT import_runs_state_check CHECK (state IN ('pending', 'running', 'paused', 'completed', 'completed_with_issues', 'failed', 'cancelled'))"
        );

        Schema::create('raw_records', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('source_version_id')
                ->constrained('source_versions')
                ->restrictOnDelete();
            $table->string('source_table', 128);
            $table->string('source_key', 255);
            $table->jsonb('raw_json')->nullable();
            $table->text('raw_uri')->nullable();
            $table->char('content_hash', 64);
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['source_version_id', 'source_table', 'source_key']);
        });

        DB::statement(
            'ALTER TABLE raw_records ADD CONSTRAINT raw_records_payload_check CHECK (num_nonnulls(raw_json, raw_uri) >= 1)'
        );

        Schema::create('import_mappings', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('source_id')
                ->constrained('data_sources')
                ->restrictOnDelete();
            $table->string('source_table', 128);
            $table->string('external_id', 255);
            $table->string('target_type', 64);
            $table->unsignedBigInteger('target_id');
            $table->foreignId('raw_record_id')
                ->nullable()
                ->constrained('raw_records')
                ->restrictOnDelete();
            $table->string('identity_state', 32)->default('verified');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['source_id', 'source_table', 'external_id', 'target_type']);
            $table->index(['target_type', 'target_id']);
        });

        DB::statement(
            "ALTER TABLE import_mappings ADD CONSTRAINT import_mappings_identity_state_check CHECK (identity_state IN ('candidate', 'verified', 'merged', 'split', 'retired'))"
        );

        Schema::create('import_issues', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('run_id')
                ->constrained('import_runs')
                ->restrictOnDelete();
            $table->foreignId('raw_record_id')
                ->nullable()
                ->constrained('raw_records')
                ->restrictOnDelete();
            $table->string('code', 64);
            $table->string('severity', 16);
            $table->jsonb('details_json')->default(DB::raw("'{}'::jsonb"));
            $table->string('state', 24)->default('open');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->index(['run_id', 'code', 'state']);
            $table->index('raw_record_id');
        });

        DB::statement(
            "ALTER TABLE import_issues ADD CONSTRAINT import_issues_severity_check CHECK (severity IN ('info', 'warning', 'quarantine', 'error'))"
        );
        DB::statement(
            "ALTER TABLE import_issues ADD CONSTRAINT import_issues_state_check CHECK (state IN ('open', 'resolved', 'ignored'))"
        );

        Schema::create('attribution_records', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('data_source_id')
                ->constrained('data_sources')
                ->restrictOnDelete();
            $table->foreignId('source_version_id')
                ->nullable()
                ->constrained('source_versions')
                ->restrictOnDelete();
            $table->foreignId('license_id')
                ->constrained('licenses')
                ->restrictOnDelete();
            $table->string('target_type', 64);
            $table->unsignedBigInteger('target_id');
            $table->text('attribution_text');
            $table->string('rights_state', 32);
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->index(['target_type', 'target_id']);
            $table->index(['license_id', 'rights_state']);
        });

        DB::statement(
            "ALTER TABLE attribution_records ADD CONSTRAINT attribution_records_rights_state_check CHECK (rights_state IN ('verified', 'pending', 'restricted', 'withdrawn'))"
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('attribution_records');
        Schema::dropIfExists('import_issues');
        Schema::dropIfExists('import_mappings');
        Schema::dropIfExists('raw_records');
        Schema::dropIfExists('import_runs');
        Schema::dropIfExists('source_versions');
        Schema::dropIfExists('data_sources');
    }
};
