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
        Schema::create('scripture_relation_types', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->string('code', 64)->unique();
            $table->string('target_scope', 24);
            $table->string('directionality', 24)->default('directed');
            $table->string('evidence_policy', 32)->default('citation_preferred');
            $table->jsonb('localized_labels')->default(DB::raw("'{}'::jsonb"));
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
        });

        DB::statement("ALTER TABLE scripture_relation_types ADD CONSTRAINT scripture_rel_types_scope_check CHECK (target_scope IN ('surah', 'verse', 'verse_verse'))");
        DB::statement("ALTER TABLE scripture_relation_types ADD CONSTRAINT scripture_rel_types_dir_check CHECK (directionality IN ('directed', 'symmetric'))");

        Schema::create('hadith_surah_relations', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('surah_id')
                ->constrained('quran_surahs')
                ->restrictOnDelete();
            $table->foreignId('hadith_id')
                ->nullable()
                ->constrained('hadiths')
                ->restrictOnDelete();
            $table->foreignId('narration_id')
                ->nullable()
                ->constrained('hadith_narrations')
                ->restrictOnDelete();
            $table->foreignId('relation_type_id')
                ->constrained('scripture_relation_types')
                ->restrictOnDelete();
            $table->string('review_state', 32)->default('draft');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->index(['surah_id', 'relation_type_id', 'id'], 'hsr_surah_type_id_idx');
        });

        DB::statement('ALTER TABLE hadith_surah_relations ADD CONSTRAINT hsr_single_hadith_target_check CHECK (num_nonnulls(hadith_id, narration_id) = 1)');
        DB::statement('CREATE UNIQUE INDEX hsr_surah_hadith_type_unique ON hadith_surah_relations (surah_id, hadith_id, relation_type_id) WHERE hadith_id IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX hsr_surah_narration_type_unique ON hadith_surah_relations (surah_id, narration_id, relation_type_id) WHERE narration_id IS NOT NULL');
        DB::statement('CREATE INDEX hsr_hadith_idx ON hadith_surah_relations (hadith_id, relation_type_id) WHERE hadith_id IS NOT NULL');
        DB::statement('CREATE INDEX hsr_narration_idx ON hadith_surah_relations (narration_id, relation_type_id) WHERE narration_id IS NOT NULL');

        Schema::create('hadith_verse_relations', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('verse_id')
                ->constrained('quran_verses')
                ->restrictOnDelete();
            $table->foreignId('hadith_id')
                ->nullable()
                ->constrained('hadiths')
                ->restrictOnDelete();
            $table->foreignId('narration_id')
                ->nullable()
                ->constrained('hadith_narrations')
                ->restrictOnDelete();
            $table->foreignId('relation_type_id')
                ->constrained('scripture_relation_types')
                ->restrictOnDelete();
            $table->string('review_state', 32)->default('draft');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->index(['verse_id', 'relation_type_id', 'id'], 'hvr_verse_type_id_idx');
        });

        DB::statement('ALTER TABLE hadith_verse_relations ADD CONSTRAINT hvr_single_hadith_target_check CHECK (num_nonnulls(hadith_id, narration_id) = 1)');
        DB::statement('CREATE UNIQUE INDEX hvr_verse_hadith_type_unique ON hadith_verse_relations (verse_id, hadith_id, relation_type_id) WHERE hadith_id IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX hvr_verse_narration_type_unique ON hadith_verse_relations (verse_id, narration_id, relation_type_id) WHERE narration_id IS NOT NULL');
        DB::statement('CREATE INDEX hvr_hadith_idx ON hadith_verse_relations (hadith_id, relation_type_id) WHERE hadith_id IS NOT NULL');
        DB::statement('CREATE INDEX hvr_narration_idx ON hadith_verse_relations (narration_id, relation_type_id) WHERE narration_id IS NOT NULL');

        Schema::create('verse_relations', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('from_verse_id')
                ->constrained('quran_verses')
                ->restrictOnDelete();
            $table->foreignId('to_verse_id')
                ->constrained('quran_verses')
                ->restrictOnDelete();
            $table->foreignId('relation_type_id')
                ->constrained('scripture_relation_types')
                ->restrictOnDelete();
            $table->string('review_state', 32)->default('draft');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['from_verse_id', 'to_verse_id', 'relation_type_id'], 'verse_relations_unique');
            $table->index(['to_verse_id', 'relation_type_id']);
        });

        DB::statement('ALTER TABLE verse_relations ADD CONSTRAINT verse_relations_no_self_link_check CHECK (from_verse_id <> to_verse_id)');

        Schema::create('scripture_relation_evidence', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('hadith_surah_relation_id')
                ->nullable()
                ->constrained('hadith_surah_relations')
                ->restrictOnDelete();
            $table->foreignId('hadith_verse_relation_id')
                ->nullable()
                ->constrained('hadith_verse_relations')
                ->restrictOnDelete();
            $table->foreignId('verse_relation_id')
                ->nullable()
                ->constrained('verse_relations')
                ->restrictOnDelete();
            $table->foreignId('hadith_relation_id')
                ->nullable()
                ->constrained('hadith_relations')
                ->restrictOnDelete();
            $table->foreignId('citation_id')
                ->nullable()
                ->constrained('source_citations')
                ->restrictOnDelete();
            $table->foreignId('scholar_id')
                ->nullable()
                ->constrained('persons')
                ->restrictOnDelete();
            $table->foreignId('raw_record_id')
                ->nullable()
                ->constrained('raw_records')
                ->restrictOnDelete();
            $table->string('origin', 32)->default('editorial');
            $table->text('original_statement')->nullable();
            $table->text('explanation')->nullable();
            $table->string('review_state', 32)->default('draft');
            $table->integer('revision')->default(1);
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
        });

        DB::statement('ALTER TABLE scripture_relation_evidence ADD CONSTRAINT sre_single_relation_check CHECK (num_nonnulls(hadith_surah_relation_id, hadith_verse_relation_id, verse_relation_id, hadith_relation_id) = 1)');

        OutboxTriggerInstaller::install('hadith_surah_relations', 'scripture_relation', 'id');
        OutboxTriggerInstaller::install('hadith_verse_relations', 'scripture_relation', 'id');
        OutboxTriggerInstaller::install('verse_relations', 'scripture_relation', 'id');
        OutboxTriggerInstaller::install('scripture_relation_evidence', 'scripture_relation', 'id');
    }

    public function down(): void
    {
        foreach (['scripture_relation_evidence', 'verse_relations', 'hadith_verse_relations', 'hadith_surah_relations'] as $t) {
            if (Schema::hasTable($t)) {
                OutboxTriggerInstaller::uninstall($t);
            }
        }

        Schema::dropIfExists('scripture_relation_evidence');
        Schema::dropIfExists('verse_relations');
        Schema::dropIfExists('hadith_verse_relations');
        Schema::dropIfExists('hadith_surah_relations');
        Schema::dropIfExists('scripture_relation_types');
    }
};
