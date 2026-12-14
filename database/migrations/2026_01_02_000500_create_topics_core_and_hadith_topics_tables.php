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
        Schema::create('topics', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->uuid('public_id')->unique();
            $table->foreignId('parent_id')
                ->nullable()
                ->constrained('topics')
                ->restrictOnDelete();
            $table->string('code', 128)->unique();
            $table->string('state', 24)->default('active');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->index(['parent_id']);
        });

        DB::statement('ALTER TABLE topics ADD CONSTRAINT topics_no_self_parent_check CHECK (parent_id IS NULL OR parent_id <> id)');
        DB::statement("ALTER TABLE topics ADD CONSTRAINT topics_state_check CHECK (state IN ('active', 'draft', 'merged', 'withdrawn'))");

        // Indirect cycle prevention via recursive CTE trigger (§4.5, §4.5.1).
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION ehadis_prevent_topic_cycle()
RETURNS TRIGGER
LANGUAGE plpgsql
AS $$
DECLARE
    v_cycle BOOLEAN;
BEGIN
    IF NEW.parent_id IS NULL THEN
        RETURN NEW;
    END IF;

    IF NEW.id IS NOT NULL AND NEW.parent_id = NEW.id THEN
        RAISE EXCEPTION 'Topic hierarchy self-cycle detected for topic_id=%', NEW.id
            USING ERRCODE = '23514';
    END IF;

    IF NEW.id IS NOT NULL THEN
        WITH RECURSIVE ancestors(id, parent_id, depth) AS (
            SELECT t.id, t.parent_id, 1
            FROM topics t
            WHERE t.id = NEW.parent_id
            UNION ALL
            SELECT t.id, t.parent_id, a.depth + 1
            FROM topics t
            JOIN ancestors a ON t.id = a.parent_id
            WHERE a.depth < 128
        )
        SELECT EXISTS(SELECT 1 FROM ancestors WHERE id = NEW.id) INTO v_cycle;

        IF v_cycle THEN
            RAISE EXCEPTION 'Topic hierarchy cycle detected for topic_id=% parent_id=%', NEW.id, NEW.parent_id
                USING ERRCODE = '23514';
        END IF;
    END IF;

    RETURN NEW;
END;
$$;

CREATE TRIGGER topics_prevent_cycle_trg
BEFORE INSERT OR UPDATE OF parent_id ON topics
FOR EACH ROW
EXECUTE FUNCTION ehadis_prevent_topic_cycle();
SQL);

        Schema::create('topic_translations', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('topic_id')
                ->constrained('topics')
                ->restrictOnDelete();
            $table->foreignId('locale_id')
                ->constrained('locales')
                ->restrictOnDelete();
            $table->text('name');
            $table->text('description')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['topic_id', 'locale_id']);
        });

        Schema::create('topic_aliases', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('topic_id')
                ->constrained('topics')
                ->restrictOnDelete();
            $table->foreignId('locale_id')
                ->constrained('locales')
                ->restrictOnDelete();
            $table->text('alias');
            $table->text('normalized_alias');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['topic_id', 'locale_id', 'normalized_alias']);
        });

        Schema::create('topic_relations', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('from_topic_id')
                ->constrained('topics')
                ->restrictOnDelete();
            $table->foreignId('to_topic_id')
                ->constrained('topics')
                ->restrictOnDelete();
            $table->string('type', 32);
            $table->foreignId('citation_id')
                ->nullable()
                ->constrained('source_citations')
                ->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['from_topic_id', 'to_topic_id', 'type']);
        });

        DB::statement('ALTER TABLE topic_relations ADD CONSTRAINT topic_relations_no_self_link_check CHECK (from_topic_id <> to_topic_id)');
        DB::statement("ALTER TABLE topic_relations ADD CONSTRAINT topic_relations_type_check CHECK (type IN ('related', 'broader_cross', 'see_also'))");

        Schema::create('hadith_topics', function (Blueprint $table): void {
            $table->foreignId('hadith_id')
                ->constrained('hadiths')
                ->restrictOnDelete();
            $table->foreignId('topic_id')
                ->constrained('topics')
                ->restrictOnDelete();
            $table->string('review_state', 32)->default('imported_unverified');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->primary(['hadith_id', 'topic_id']);
            $table->index(['topic_id', 'hadith_id'], 'hadith_topics_topic_hadith_idx');
        });

        DB::statement("ALTER TABLE hadith_topics ADD CONSTRAINT hadith_topics_review_state_check CHECK (review_state IN ('verified', 'imported_unverified', 'candidate', 'draft'))");

        Schema::create('topic_assignment_evidence', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->unsignedBigInteger('hadith_id')->nullable();
            $table->unsignedBigInteger('topic_id');
            $table->string('origin', 32);
            $table->foreignId('author_id')
                ->nullable()
                ->constrained('users')
                ->restrictOnDelete();
            $table->foreignId('citation_id')
                ->nullable()
                ->constrained('source_citations')
                ->restrictOnDelete();
            $table->foreignId('raw_record_id')
                ->nullable()
                ->constrained('raw_records')
                ->restrictOnDelete();
            $table->text('explanation')->nullable();
            $table->string('review_state', 32)->default('imported_unverified');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->index(['hadith_id', 'topic_id']);
        });

        DB::statement('ALTER TABLE topic_assignment_evidence ADD CONSTRAINT topic_assignment_evidence_hadith_topic_fk FOREIGN KEY (hadith_id, topic_id) REFERENCES hadith_topics (hadith_id, topic_id) ON DELETE RESTRICT');
        DB::statement('ALTER TABLE topic_assignment_evidence ADD CONSTRAINT topic_assignment_evidence_target_check CHECK (hadith_id IS NOT NULL)');
        DB::statement("ALTER TABLE topic_assignment_evidence ADD CONSTRAINT topic_assignment_evidence_origin_check CHECK (origin IN ('dataset_import', 'scholarly_citation', 'editorial', 'ai_candidate'))");
        DB::statement("ALTER TABLE topic_assignment_evidence ADD CONSTRAINT topic_assignment_evidence_review_state_check CHECK (review_state IN ('verified', 'imported_unverified', 'candidate', 'draft'))");

        OutboxTriggerInstaller::install('topics', 'topic', 'id');
        OutboxTriggerInstaller::install('topic_translations', 'topic', 'topic_id');
        OutboxTriggerInstaller::install('topic_aliases', 'topic', 'topic_id');
        OutboxTriggerInstaller::install('hadith_topics', 'hadith', 'hadith_id');
    }

    public function down(): void
    {
        foreach (['hadith_topics', 'topic_aliases', 'topic_translations', 'topics'] as $t) {
            if (Schema::hasTable($t)) {
                OutboxTriggerInstaller::uninstall($t);
            }
        }

        DB::unprepared('DROP TRIGGER IF EXISTS topics_prevent_cycle_trg ON topics; DROP FUNCTION IF EXISTS ehadis_prevent_topic_cycle();');

        Schema::dropIfExists('topic_assignment_evidence');
        Schema::dropIfExists('hadith_topics');
        Schema::dropIfExists('topic_relations');
        Schema::dropIfExists('topic_aliases');
        Schema::dropIfExists('topic_translations');
        Schema::dropIfExists('topics');
    }
};
