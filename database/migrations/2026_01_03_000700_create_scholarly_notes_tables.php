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
        Schema::create('scholarly_notes', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->uuid('public_id')->unique();
            $table->foreignId('hadith_id')
                ->nullable()
                ->constrained('hadiths')
                ->restrictOnDelete();
            $table->foreignId('narration_id')
                ->nullable()
                ->constrained('hadith_narrations')
                ->restrictOnDelete();
            $table->foreignId('chain_id')
                ->nullable()
                ->constrained('isnad_chains')
                ->restrictOnDelete();
            $table->foreignId('hadith_text_id')
                ->nullable()
                ->constrained('hadith_texts')
                ->restrictOnDelete();
            $table->string('kind', 32)->default('other');
            $table->foreignId('original_locale_id')
                ->nullable()
                ->constrained('locales')
                ->restrictOnDelete();
            $table->text('original_text');
            $table->foreignId('author_id')
                ->nullable()
                ->constrained('persons')
                ->restrictOnDelete();
            $table->foreignId('citation_id')
                ->nullable()
                ->constrained('source_citations')
                ->restrictOnDelete();
            $table->string('review_state', 32)->default('draft');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
        });

        DB::statement('ALTER TABLE scholarly_notes ADD CONSTRAINT scholarly_notes_single_target_check CHECK (num_nonnulls(hadith_id, narration_id, chain_id, hadith_text_id) = 1)');
        DB::statement("ALTER TABLE scholarly_notes ADD CONSTRAINT scholarly_notes_kind_check CHECK (kind IN ('lexical', 'context', 'fawaid', 'methodology', 'other'))");
        DB::statement('CREATE INDEX scholarly_notes_hadith_idx ON scholarly_notes (hadith_id) WHERE hadith_id IS NOT NULL');
        DB::statement('CREATE INDEX scholarly_notes_narration_idx ON scholarly_notes (narration_id) WHERE narration_id IS NOT NULL');
        DB::statement('CREATE INDEX scholarly_notes_chain_idx ON scholarly_notes (chain_id) WHERE chain_id IS NOT NULL');
        DB::statement('CREATE INDEX scholarly_notes_text_idx ON scholarly_notes (hadith_text_id) WHERE hadith_text_id IS NOT NULL');

        Schema::create('scholarly_note_translations', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('note_id')
                ->constrained('scholarly_notes')
                ->restrictOnDelete();
            $table->foreignId('locale_id')
                ->constrained('locales')
                ->restrictOnDelete();
            $table->text('translation');
            $table->integer('revision')->default(1);
            $table->string('review_state', 32)->default('draft');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['note_id', 'locale_id', 'revision']);
        });

        OutboxTriggerInstaller::install('scholarly_notes', 'scholarly_note', 'id');
        OutboxTriggerInstaller::install('scholarly_note_translations', 'scholarly_note', 'note_id');
    }

    public function down(): void
    {
        foreach (['scholarly_note_translations', 'scholarly_notes'] as $t) {
            if (Schema::hasTable($t)) {
                OutboxTriggerInstaller::uninstall($t);
            }
        }

        Schema::dropIfExists('scholarly_note_translations');
        Schema::dropIfExists('scholarly_notes');
    }
};
