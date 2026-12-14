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
        Schema::create('grade_terms', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->string('code', 64)->unique();
            $table->text('original_term');
            $table->string('normalization_version', 32)->default('v1');
            $table->string('display_family', 32);
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
        });

        DB::statement("ALTER TABLE grade_terms ADD CONSTRAINT grade_terms_display_family_check CHECK (display_family IN ('sahih', 'hasen', 'daif', 'mawdu', 'other'))");

        Schema::create('hadith_gradings', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('hadith_id')
                ->nullable()
                ->constrained('hadiths')
                ->restrictOnDelete();
            $table->foreignId('narration_id')
                ->nullable()
                ->constrained('hadith_narrations')
                ->restrictOnDelete();
            $table->foreignId('hadith_text_id')
                ->nullable()
                ->constrained('hadith_texts')
                ->restrictOnDelete();
            $table->foreignId('scholar_id')
                ->nullable()
                ->constrained('persons')
                ->restrictOnDelete();
            $table->foreignId('grade_term_id')
                ->constrained('grade_terms')
                ->restrictOnDelete();
            $table->text('original_statement')->nullable();
            $table->text('reasoning')->nullable();
            $table->foreignId('citation_id')
                ->nullable()
                ->constrained('source_citations')
                ->restrictOnDelete();
            $table->foreignId('raw_record_id')
                ->nullable()
                ->constrained('raw_records')
                ->restrictOnDelete();
            $table->string('review_state', 36)->default('imported_unverified_citation');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
        });

        DB::statement('ALTER TABLE hadith_gradings ADD CONSTRAINT hadith_gradings_single_target_check CHECK (num_nonnulls(hadith_id, narration_id, hadith_text_id) = 1)');
        DB::statement("ALTER TABLE hadith_gradings ADD CONSTRAINT hadith_gradings_review_state_check CHECK (review_state IN ('verified', 'imported_unverified_citation', 'disputed', 'draft'))");

        DB::statement('CREATE INDEX hadith_gradings_hadith_grade_idx ON hadith_gradings (hadith_id, grade_term_id) WHERE hadith_id IS NOT NULL');
        DB::statement('CREATE INDEX hadith_gradings_narration_grade_idx ON hadith_gradings (narration_id, grade_term_id) WHERE narration_id IS NOT NULL');
        DB::statement('CREATE INDEX hadith_gradings_text_grade_idx ON hadith_gradings (hadith_text_id, grade_term_id) WHERE hadith_text_id IS NOT NULL');
        DB::statement('CREATE INDEX hadith_gradings_scholar_idx ON hadith_gradings (scholar_id) WHERE scholar_id IS NOT NULL');

        Schema::create('classification_terms', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->string('axis', 48);
            $table->string('code', 64);
            $table->jsonb('localized_labels')->default(DB::raw("'{}'::jsonb"));
            $table->string('source', 64)->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['axis', 'code']);
        });

        DB::statement("ALTER TABLE classification_terms ADD CONSTRAINT classification_terms_axis_check CHECK (axis IN ('attribution', 'transmission_volume', 'continuity', 'speech_action', 'defect', 'qudsi'))");

        Schema::create('hadith_classifications', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('hadith_id')
                ->nullable()
                ->constrained('hadiths')
                ->restrictOnDelete();
            $table->foreignId('narration_id')
                ->nullable()
                ->constrained('hadith_narrations')
                ->restrictOnDelete();
            $table->foreignId('hadith_text_id')
                ->nullable()
                ->constrained('hadith_texts')
                ->restrictOnDelete();
            $table->foreignId('term_id')
                ->constrained('classification_terms')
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
            $table->string('review_state', 36)->default('imported_unverified_citation');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
        });

        DB::statement('ALTER TABLE hadith_classifications ADD CONSTRAINT hadith_classifications_single_target_check CHECK (num_nonnulls(hadith_id, narration_id, hadith_text_id) = 1)');
        DB::statement("ALTER TABLE hadith_classifications ADD CONSTRAINT hadith_classifications_review_state_check CHECK (review_state IN ('verified', 'imported_unverified_citation', 'disputed', 'draft'))");

        DB::statement('CREATE INDEX hadith_classifications_hadith_term_idx ON hadith_classifications (hadith_id, term_id) WHERE hadith_id IS NOT NULL');
        DB::statement('CREATE INDEX hadith_classifications_narration_term_idx ON hadith_classifications (narration_id, term_id) WHERE narration_id IS NOT NULL');

        Schema::create('narrator_evaluation_terms', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->string('code', 64)->unique();
            $table->text('original_term');
            $table->string('taxonomy', 64)->default('jarh_tadil');
            $table->string('version', 32)->default('v1');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
        });

        Schema::create('narrator_evaluations', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('narrator_id')
                ->constrained('persons')
                ->restrictOnDelete();
            $table->foreignId('critic_id')
                ->nullable()
                ->constrained('persons')
                ->restrictOnDelete();
            $table->foreignId('term_id')
                ->constrained('narrator_evaluation_terms')
                ->restrictOnDelete();
            $table->text('original_statement')->nullable();
            $table->text('context')->nullable();
            $table->foreignId('citation_id')
                ->nullable()
                ->constrained('source_citations')
                ->restrictOnDelete();
            $table->foreignId('raw_record_id')
                ->constrained('raw_records')
                ->restrictOnDelete();
            $table->string('review_state', 36)->default('imported_unverified_citation');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->index(['narrator_id', 'critic_id']);
            $table->index(['term_id']);
        });

        DB::statement("ALTER TABLE narrator_evaluations ADD CONSTRAINT narrator_evaluations_review_state_check CHECK (review_state IN ('verified', 'imported_unverified_citation', 'draft'))");

        OutboxTriggerInstaller::install('hadith_gradings', 'hadith', 'id');
        OutboxTriggerInstaller::install('hadith_classifications', 'hadith', 'id');
        OutboxTriggerInstaller::install('narrator_evaluations', 'person', 'narrator_id');
    }

    public function down(): void
    {
        foreach (['narrator_evaluations', 'hadith_classifications', 'hadith_gradings'] as $t) {
            if (Schema::hasTable($t)) {
                OutboxTriggerInstaller::uninstall($t);
            }
        }

        Schema::dropIfExists('narrator_evaluations');
        Schema::dropIfExists('narrator_evaluation_terms');
        Schema::dropIfExists('hadith_classifications');
        Schema::dropIfExists('classification_terms');
        Schema::dropIfExists('hadith_gradings');
        Schema::dropIfExists('grade_terms');
    }
};
