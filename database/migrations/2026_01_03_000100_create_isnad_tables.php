<?php

declare(strict_types=1);

use App\Support\Outbox\OutboxTriggerInstaller;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transmission_terms', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->string('code', 64)->unique();
            $table->text('original_ar');
            $table->jsonb('localized_labels')->default(DB::raw("'{}'::jsonb"));
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
        });

        Schema::create('isnad_chains', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('narration_id')
                ->constrained('hadith_narrations')
                ->restrictOnDelete();
            $table->string('source_chain_key', 128);
            $table->text('original_isnad')->nullable();
            $table->string('completeness', 32)->default('complete');
            $table->foreignId('citation_id')
                ->nullable()
                ->constrained('source_citations')
                ->restrictOnDelete();
            $table->foreignId('raw_record_id')
                ->nullable()
                ->constrained('raw_records')
                ->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['narration_id', 'source_chain_key']);
        });

        DB::statement("ALTER TABLE isnad_chains ADD CONSTRAINT isnad_chains_completeness_check CHECK (completeness IN ('complete', 'partial', 'empty', 'cyclic_flagged'))");

        Schema::create('isnad_nodes', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('chain_id')
                ->constrained('isnad_chains')
                ->restrictOnDelete();
            $table->integer('position');
            $table->smallInteger('occurrence')->default(1);
            $table->foreignId('person_id')
                ->nullable()
                ->constrained('persons')
                ->restrictOnDelete();
            $table->text('original_name')->nullable();
            $table->string('node_role', 24)->default('narrator');
            $table->foreignId('raw_record_id')
                ->nullable()
                ->constrained('raw_records')
                ->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['chain_id', 'position', 'occurrence']);
            $table->unique(['chain_id', 'id'], 'isnad_nodes_chain_id_id_unique');
            $table->index(['person_id', 'chain_id']);
        });

        DB::statement('ALTER TABLE isnad_nodes ADD CONSTRAINT isnad_nodes_position_check CHECK (position >= 0)');
        DB::statement('ALTER TABLE isnad_nodes ADD CONSTRAINT isnad_nodes_occurrence_check CHECK (occurrence >= 1)');
        DB::statement("ALTER TABLE isnad_nodes ADD CONSTRAINT isnad_nodes_role_check CHECK (node_role IN ('author', 'narrator', 'companion', 'prophet', 'unknown'))");

        Schema::create('isnad_edges', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->unsignedBigInteger('chain_id');
            $table->unsignedBigInteger('from_node_id');
            $table->unsignedBigInteger('to_node_id');
            $table->foreignId('transmission_term_id')
                ->nullable()
                ->constrained('transmission_terms')
                ->restrictOnDelete();
            $table->text('original_phrase')->nullable();
            $table->text('evidence')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->index(['chain_id', 'from_node_id', 'to_node_id']);
        });

        DB::statement('ALTER TABLE isnad_edges ADD CONSTRAINT isnad_edges_from_node_fk FOREIGN KEY (chain_id, from_node_id) REFERENCES isnad_nodes (chain_id, id) ON DELETE RESTRICT');
        DB::statement('ALTER TABLE isnad_edges ADD CONSTRAINT isnad_edges_to_node_fk FOREIGN KEY (chain_id, to_node_id) REFERENCES isnad_nodes (chain_id, id) ON DELETE RESTRICT');
        DB::statement('ALTER TABLE isnad_edges ADD CONSTRAINT isnad_edges_no_self_loop_check CHECK (from_node_id <> to_node_id)');

        Schema::create('isnad_defects', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('chain_id')
                ->constrained('isnad_chains')
                ->restrictOnDelete();
            $table->string('defect_type', 64);
            $table->foreignId('scholar_id')
                ->nullable()
                ->constrained('persons')
                ->restrictOnDelete();
            $table->foreignId('citation_id')
                ->nullable()
                ->constrained('source_citations')
                ->restrictOnDelete();
            $table->text('description')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
        });

        // Extend hadith_gradings with chain_id FK + 4-column num_nonnulls=1 constraint (per TASK-0207 / TASK-0301).
        Schema::table('hadith_gradings', function (Blueprint $table): void {
            $table->foreignId('chain_id')
                ->nullable()
                ->after('hadith_text_id')
                ->constrained('isnad_chains')
                ->restrictOnDelete();
        });

        DB::statement('ALTER TABLE hadith_gradings DROP CONSTRAINT hadith_gradings_single_target_check');
        DB::statement('ALTER TABLE hadith_gradings ADD CONSTRAINT hadith_gradings_single_target_check CHECK (num_nonnulls(hadith_id, narration_id, hadith_text_id, chain_id) = 1)');
        DB::statement('CREATE INDEX hadith_gradings_chain_grade_idx ON hadith_gradings (chain_id, grade_term_id) WHERE chain_id IS NOT NULL');

        OutboxTriggerInstaller::install('isnad_chains', 'isnad', 'id');
        OutboxTriggerInstaller::install('isnad_nodes', 'isnad', 'chain_id');
        OutboxTriggerInstaller::install('isnad_edges', 'isnad', 'chain_id');
        OutboxTriggerInstaller::install('isnad_defects', 'isnad', 'chain_id');
    }

    public function down(): void
    {
        foreach (['isnad_defects', 'isnad_edges', 'isnad_nodes', 'isnad_chains'] as $t) {
            if (Schema::hasTable($t)) {
                OutboxTriggerInstaller::uninstall($t);
            }
        }

        if (Schema::hasColumn('hadith_gradings', 'chain_id')) {
            DB::statement('DROP INDEX IF EXISTS hadith_gradings_chain_grade_idx');
            DB::statement('ALTER TABLE hadith_gradings DROP CONSTRAINT IF EXISTS hadith_gradings_single_target_check');
            Schema::table('hadith_gradings', function (Blueprint $table): void {
                $table->dropForeign(['chain_id']);
                $table->dropColumn('chain_id');
            });
            DB::statement('ALTER TABLE hadith_gradings ADD CONSTRAINT hadith_gradings_single_target_check CHECK (num_nonnulls(hadith_id, narration_id, hadith_text_id) = 1)');
        }

        Schema::dropIfExists('isnad_defects');
        Schema::dropIfExists('isnad_edges');
        Schema::dropIfExists('isnad_nodes');
        Schema::dropIfExists('isnad_chains');
        Schema::dropIfExists('transmission_terms');
    }
};
