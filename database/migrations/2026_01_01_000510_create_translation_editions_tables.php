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
        Schema::create('translation_editions', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->text('public_id')->unique();
            $table->foreignId('locale_id')
                ->constrained('locales')
                ->restrictOnDelete();
            $table->unsignedBigInteger('work_edition_id')->nullable();
            $table->text('code')->unique();
            $table->text('kind');
            $table->text('title');
            $table->foreignId('license_id')
                ->constrained('licenses')
                ->restrictOnDelete();
            $table->foreignId('source_citation_id')
                ->nullable()
                ->constrained('source_citations')
                ->restrictOnDelete();
            $table->text('state')->default('draft');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['id', 'locale_id'], 'translation_editions_id_locale_unique');
            $table->index(['locale_id', 'state', 'kind'], 'translation_editions_lookup_idx');
            $table->index('work_edition_id', 'translation_editions_work_edition_idx');
        });

        DB::statement(
            "ALTER TABLE translation_editions ADD CONSTRAINT translation_editions_kind_check CHECK (kind IN ('licensed', 'import', 'community'))"
        );
        DB::statement(
            "ALTER TABLE translation_editions ADD CONSTRAINT translation_editions_state_check CHECK (state IN ('draft', 'published', 'withdrawn', 'suspended'))"
        );
        DB::statement(<<<'SQL'
ALTER TABLE translation_editions
    ADD CONSTRAINT translation_editions_work_edition_locale_fk
    FOREIGN KEY (work_edition_id, locale_id)
    REFERENCES work_editions (id, locale_id)
    ON DELETE RESTRICT
SQL);

        Schema::create('translation_edition_contributors', function (Blueprint $table): void {
            $table->foreignId('edition_id')
                ->constrained('translation_editions')
                ->restrictOnDelete();
            $table->foreignId('person_id')
                ->constrained('persons')
                ->restrictOnDelete();
            $table->foreignId('role_id')
                ->constrained('contributor_roles')
                ->restrictOnDelete();
            $table->foreignId('citation_id')
                ->nullable()
                ->constrained('source_citations')
                ->restrictOnDelete();
            $table->smallInteger('credit_order')->default(1);
            $table->text('credited_name')->nullable();
            $table->text('review_state')->default('draft');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->primary(['edition_id', 'person_id', 'role_id'], 'translation_edition_contributors_pk');
        });

        DB::statement('ALTER TABLE translation_edition_contributors ADD CONSTRAINT translation_edition_contributors_order_check CHECK (credit_order > 0)');
        DB::statement(
            "ALTER TABLE translation_edition_contributors ADD CONSTRAINT translation_edition_contributors_review_state_check CHECK (review_state IN ('draft', 'pending_review', 'verified', 'rejected'))"
        );

        // Bidirectional DB guard: linked bibliographic translation editions must never carry separate direct contributors (§5.1).
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION ehadis_guard_translation_edition_contributors()
RETURNS TRIGGER AS $$
DECLARE
    linked_work_edition_id BIGINT;
BEGIN
    SELECT work_edition_id INTO linked_work_edition_id
    FROM translation_editions
    WHERE id = NEW.edition_id;

    IF linked_work_edition_id IS NOT NULL THEN
        RAISE EXCEPTION 'Cannot attach direct contributors when translation_editions.work_edition_id (%) is set.', linked_work_edition_id
            USING ERRCODE = '23514';
    END IF;

    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

CREATE TRIGGER translation_edition_contributors_guard_trg
BEFORE INSERT OR UPDATE ON translation_edition_contributors
FOR EACH ROW
EXECUTE FUNCTION ehadis_guard_translation_edition_contributors();

CREATE OR REPLACE FUNCTION ehadis_guard_translation_edition_work_link()
RETURNS TRIGGER AS $$
BEGIN
    IF NEW.work_edition_id IS NOT NULL AND EXISTS (
        SELECT 1 FROM translation_edition_contributors WHERE edition_id = NEW.id
    ) THEN
        RAISE EXCEPTION 'Cannot set work_edition_id on translation_editions (%) while direct translation_edition_contributors exist.', NEW.id
            USING ERRCODE = '23514';
    END IF;

    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

CREATE TRIGGER translation_editions_work_link_guard_trg
BEFORE UPDATE OF work_edition_id ON translation_editions
FOR EACH ROW
EXECUTE FUNCTION ehadis_guard_translation_edition_work_link();
SQL);

        OutboxTriggerInstaller::install('translation_editions', 'translation_edition', 'id');
        OutboxTriggerInstaller::install('translation_edition_contributors', 'translation_edition', 'edition_id');
    }

    public function down(): void
    {
        OutboxTriggerInstaller::uninstall('translation_edition_contributors');
        OutboxTriggerInstaller::uninstall('translation_editions');

        DB::unprepared(<<<'SQL'
DROP TRIGGER IF EXISTS translation_editions_work_link_guard_trg ON translation_editions;
DROP TRIGGER IF EXISTS translation_edition_contributors_guard_trg ON translation_edition_contributors;
DROP FUNCTION IF EXISTS ehadis_guard_translation_edition_work_link();
DROP FUNCTION IF EXISTS ehadis_guard_translation_edition_contributors();
SQL);

        Schema::dropIfExists('translation_edition_contributors');
        Schema::dropIfExists('translation_editions');
    }
};
