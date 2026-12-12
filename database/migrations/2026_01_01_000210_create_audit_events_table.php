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
        Schema::create('audit_events', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->uuid('event_uuid')->unique();
            $table->string('actor_type', 24);
            $table->foreignId('actor_user_id')
                ->nullable()
                ->constrained('users')
                ->restrictOnDelete();
            $table->string('action', 96);
            $table->string('target_type', 64);
            $table->unsignedBigInteger('target_id')->nullable();
            $table->char('source_ip_hash', 64)->nullable();
            $table->string('request_id', 64)->nullable();
            $table->text('reason')->nullable();
            $table->jsonb('metadata_json')->default(DB::raw("'{}'::jsonb"));
            $table->timestampTz('occurred_at')->useCurrent();
        });

        DB::statement(
            "ALTER TABLE audit_events ADD CONSTRAINT audit_events_actor_type_check CHECK (actor_type IN ('user', 'system', 'cli', 'worker'))"
        );
        DB::statement(
            "ALTER TABLE audit_events ADD CONSTRAINT audit_events_actor_user_check CHECK ((actor_type = 'user' AND actor_user_id IS NOT NULL) OR (actor_type <> 'user'))"
        );

        DB::statement('CREATE INDEX audit_events_target_idx ON audit_events (target_type, target_id, occurred_at DESC)');
        DB::statement('CREATE INDEX audit_events_actor_idx ON audit_events (actor_user_id, occurred_at DESC)');
        DB::statement('CREATE INDEX audit_events_action_idx ON audit_events (action, occurred_at DESC)');

        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION prevent_audit_events_mutation()
RETURNS TRIGGER AS $$
BEGIN
    RAISE EXCEPTION 'audit_events is immutable (append-only)';
END;
$$ LANGUAGE plpgsql;

CREATE TRIGGER audit_events_immutable_trg
BEFORE UPDATE OR DELETE ON audit_events
FOR EACH ROW EXECUTE FUNCTION prevent_audit_events_mutation();
SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS audit_events_immutable_trg ON audit_events;');
        DB::unprepared('DROP FUNCTION IF EXISTS prevent_audit_events_mutation();');
        Schema::dropIfExists('audit_events');
    }
};
