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
        Schema::create('translation_targets', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('hadith_text_id')
                ->nullable()
                ->constrained('hadith_texts')
                ->restrictOnDelete();
            $table->foreignId('verse_text_id')
                ->nullable()
                ->constrained('quran_verse_texts')
                ->restrictOnDelete();
            // commentary_id and tafsir_entry_id FKs are attached in TASK-0701.
            $table->unsignedBigInteger('commentary_id')->nullable();
            $table->unsignedBigInteger('tafsir_entry_id')->nullable();
            $table->foreignId('locale_id')
                ->constrained('locales')
                ->restrictOnDelete();
            $table->unsignedBigInteger('edition_id');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['id', 'locale_id'], 'translation_targets_id_locale_unique');
            $table->index(['edition_id', 'locale_id']);
        });

        DB::statement('ALTER TABLE translation_targets ADD CONSTRAINT translation_targets_edition_locale_fk FOREIGN KEY (edition_id, locale_id) REFERENCES translation_editions (id, locale_id) ON DELETE RESTRICT');
        DB::statement('ALTER TABLE translation_targets ADD CONSTRAINT translation_targets_single_source_check CHECK (num_nonnulls(hadith_text_id, verse_text_id, commentary_id, tafsir_entry_id) = 1)');
        DB::statement('CREATE UNIQUE INDEX translation_targets_hadith_edition_unique ON translation_targets (hadith_text_id, edition_id) WHERE hadith_text_id IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX translation_targets_verse_edition_unique ON translation_targets (verse_text_id, edition_id) WHERE verse_text_id IS NOT NULL');

        Schema::create('translation_revisions', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('target_id')
                ->constrained('translation_targets')
                ->restrictOnDelete();
            $table->foreignId('parent_revision_id')
                ->nullable()
                ->constrained('translation_revisions')
                ->restrictOnDelete();
            $table->text('text');
            $table->char('content_hash', 64);
            $table->char('source_text_hash', 64);
            $table->string('source_locale', 32)->default('ar');
            $table->string('origin', 24);
            $table->foreignId('author_user_id')
                ->nullable()
                ->constrained('users')
                ->restrictOnDelete();
            $table->foreignId('translator_person_id')
                ->nullable()
                ->constrained('persons')
                ->restrictOnDelete();
            $table->foreignId('license_id')
                ->constrained('licenses')
                ->restrictOnDelete();
            $table->foreignId('citation_id')
                ->nullable()
                ->constrained('source_citations')
                ->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['target_id', 'id'], 'translation_revisions_target_id_id_unique');
            $table->index(['target_id', 'created_at']);
        });

        DB::statement("ALTER TABLE translation_revisions ADD CONSTRAINT translation_revisions_origin_check CHECK (origin IN ('human', 'ai', 'import'))");

        // Immutable revisions: forbid UPDATE and DELETE at the PostgreSQL trigger level (§5.1).
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION ehadis_forbid_translation_revision_mutation()
RETURNS TRIGGER
LANGUAGE plpgsql
AS $$
BEGIN
    RAISE EXCEPTION 'translation_revisions rows are immutable (id=%)', OLD.id
        USING ERRCODE = '23514';
END;
$$;

CREATE TRIGGER translation_revisions_immutable_trg
BEFORE UPDATE OR DELETE ON translation_revisions
FOR EACH ROW
EXECUTE FUNCTION ehadis_forbid_translation_revision_mutation();
SQL);

        Schema::create('translation_publications', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->unsignedBigInteger('target_id')->unique();
            $table->unsignedBigInteger('current_revision_id');
            $table->integer('publication_version')->default(1);
            $table->timestampTz('approved_at')->useCurrent();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
        });

        DB::statement('ALTER TABLE translation_publications ADD CONSTRAINT translation_publications_target_rev_fk FOREIGN KEY (target_id, current_revision_id) REFERENCES translation_revisions (target_id, id) ON DELETE RESTRICT');
        DB::statement('ALTER TABLE translation_publications ADD CONSTRAINT translation_publications_version_check CHECK (publication_version >= 1)');

        // Attach deferred FK on quran_spoken_translations from TASK-0305.
        if (Schema::hasTable('quran_spoken_translations')) {
            DB::statement('ALTER TABLE quran_spoken_translations ADD CONSTRAINT quran_spoken_translations_rev_fk FOREIGN KEY (translation_revision_id) REFERENCES translation_revisions (id) ON DELETE RESTRICT');
        }

        // Read-only SQL view (no physical quran_translations table — §4.5).
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE VIEW quran_translations AS
SELECT
    tt.id AS target_id,
    qv.surah_id,
    qv.verse_number,
    tt.verse_text_id,
    tt.locale_id,
    tt.edition_id,
    tp.current_revision_id AS revision_id,
    tp.publication_version,
    tr.text,
    tr.content_hash,
    tr.origin,
    tp.approved_at
FROM translation_targets tt
JOIN translation_publications tp ON tp.target_id = tt.id
JOIN translation_revisions tr ON tr.id = tp.current_revision_id
JOIN quran_verse_texts qvt ON qvt.id = tt.verse_text_id
JOIN quran_verses qv ON qv.id = qvt.verse_id
WHERE tt.verse_text_id IS NOT NULL;
SQL);

        OutboxTriggerInstaller::install('translation_publications', 'translation_publication', 'id');
    }

    public function down(): void
    {
        if (Schema::hasTable('translation_publications')) {
            OutboxTriggerInstaller::uninstall('translation_publications');
        }

        DB::unprepared('DROP VIEW IF EXISTS quran_translations;');

        if (Schema::hasTable('quran_spoken_translations')) {
            DB::statement('ALTER TABLE quran_spoken_translations DROP CONSTRAINT IF EXISTS quran_spoken_translations_rev_fk');
        }

        DB::unprepared('DROP TRIGGER IF EXISTS translation_revisions_immutable_trg ON translation_revisions; DROP FUNCTION IF EXISTS ehadis_forbid_translation_revision_mutation();');

        Schema::dropIfExists('translation_publications');
        Schema::dropIfExists('translation_revisions');
        Schema::dropIfExists('translation_targets');
    }
};
