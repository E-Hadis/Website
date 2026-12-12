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
        Schema::create('outbox_events', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->text('event_type');
            $table->text('aggregate_type');
            $table->unsignedBigInteger('aggregate_id');
            $table->bigInteger('aggregate_revision')->default(1);
            $table->jsonb('payload');
            $table->timestampTz('occurred_at')->useCurrent();
            $table->timestampTz('processed_at')->nullable();
            $table->integer('attempts')->default(0);

            $table->index(['aggregate_type', 'aggregate_id', 'aggregate_revision'], 'outbox_events_aggregate_idx');
        });

        DB::statement('ALTER TABLE outbox_events ADD CONSTRAINT outbox_events_attempts_check CHECK (attempts >= 0)');
        DB::statement('CREATE INDEX outbox_events_unprocessed_idx ON outbox_events (occurred_at, id) WHERE processed_at IS NULL');

        Schema::create('outbox_sink_states', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('outbox_event_id')
                ->constrained('outbox_events')
                ->restrictOnDelete();
            $table->text('sink_name');
            $table->text('state')->default('pending');
            $table->integer('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->timestampTz('next_retry_at')->nullable();
            $table->bigInteger('acked_revision')->nullable();
            $table->timestampTz('acked_at')->nullable();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['outbox_event_id', 'sink_name']);
        });

        DB::statement(
            "ALTER TABLE outbox_sink_states ADD CONSTRAINT outbox_sink_states_sink_check CHECK (sink_name IN ('snapshot', 'redis', 'typesense', 'cdn'))"
        );
        DB::statement(
            "ALTER TABLE outbox_sink_states ADD CONSTRAINT outbox_sink_states_state_check CHECK (state IN ('pending', 'acked', 'failed', 'dead_letter', 'skipped'))"
        );
        DB::statement('ALTER TABLE outbox_sink_states ADD CONSTRAINT outbox_sink_states_attempts_check CHECK (attempts >= 0)');
        DB::statement(
            "CREATE INDEX outbox_sink_states_retry_idx ON outbox_sink_states (sink_name, next_retry_at, outbox_event_id) WHERE state IN ('pending', 'failed')"
        );

        Schema::create('projection_jobs', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->text('idempotency_key')->unique();
            $table->text('entity_type');
            $table->unsignedBigInteger('entity_id');
            $table->text('locale')->default('global');
            $table->text('projection_kind');
            $table->bigInteger('target_revision');
            $table->text('state')->default('pending');
            $table->integer('retries')->default(0);
            $table->text('last_error')->nullable();
            $table->timestampTz('available_at')->useCurrent();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->index(['entity_type', 'entity_id', 'projection_kind', 'target_revision'], 'projection_jobs_entity_idx');
        });

        DB::statement(
            "ALTER TABLE projection_jobs ADD CONSTRAINT projection_jobs_state_check CHECK (state IN ('pending', 'running', 'completed', 'failed', 'dead_letter'))"
        );
        DB::statement('ALTER TABLE projection_jobs ADD CONSTRAINT projection_jobs_retries_check CHECK (retries >= 0)');
        DB::statement(
            "CREATE INDEX projection_jobs_pending_idx ON projection_jobs (state, available_at) WHERE state IN ('pending', 'failed')"
        );

        Schema::create('projection_dependencies', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->text('source_type');
            $table->unsignedBigInteger('source_id');
            $table->text('dependent_entity_type');
            $table->unsignedBigInteger('dependent_entity_id');
            $table->text('dependent_locale')->default('global');
            $table->text('dependent_kind');
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(
                ['source_type', 'source_id', 'dependent_entity_type', 'dependent_entity_id', 'dependent_locale', 'dependent_kind'],
                'projection_dependencies_unique_edge'
            );
            $table->index(['source_type', 'source_id'], 'projection_dependencies_source_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('projection_dependencies');
        Schema::dropIfExists('projection_jobs');
        Schema::dropIfExists('outbox_sink_states');
        Schema::dropIfExists('outbox_events');
    }
};
