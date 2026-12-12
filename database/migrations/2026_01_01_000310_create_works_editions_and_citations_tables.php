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
        Schema::create('works', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->uuid('public_id')->unique();
            $table->text('original_title');
            $table->string('work_type', 48)->nullable();
            $table->foreignId('primary_language_id')
                ->nullable()
                ->constrained('locales')
                ->restrictOnDelete();
            $table->string('publication_state', 24)->default('draft');
            $table->foreignId('raw_record_id')
                ->nullable()
                ->constrained('raw_records')
                ->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->index('publication_state');
        });

        DB::statement(
            "ALTER TABLE works ADD CONSTRAINT works_publication_state_check CHECK (publication_state IN ('draft', 'published', 'withdrawn'))"
        );

        Schema::create('work_titles', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('work_id')
                ->constrained('works')
                ->restrictOnDelete();
            $table->foreignId('locale_id')
                ->nullable()
                ->constrained('locales')
                ->restrictOnDelete();
            $table->text('title');
            $table->string('title_type', 32)->default('known');
            $table->unsignedBigInteger('citation_id')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->index(['work_id', 'locale_id', 'title_type']);
        });

        DB::statement(
            "ALTER TABLE work_titles ADD CONSTRAINT work_titles_title_type_check CHECK (title_type IN ('primary', 'known', 'short', 'alias', 'transliteration'))"
        );
        DB::statement(
            "CREATE UNIQUE INDEX work_titles_primary_locale_unique_idx ON work_titles (work_id, locale_id) WHERE title_type = 'primary' AND locale_id IS NOT NULL"
        );

        Schema::create('contributor_roles', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->string('code', 48)->unique();
            $table->string('scope_policy', 24);
            $table->string('state', 24)->default('active');
            $table->timestampTz('created_at')->useCurrent();
        });

        DB::statement(
            "ALTER TABLE contributor_roles ADD CONSTRAINT contributor_roles_scope_policy_check CHECK (scope_policy IN ('work', 'edition', 'both'))"
        );
        DB::statement(
            "ALTER TABLE contributor_roles ADD CONSTRAINT contributor_roles_state_check CHECK (state IN ('active', 'deprecated'))"
        );

        Schema::create('contributor_role_translations', function (Blueprint $table): void {
            $table->foreignId('role_id')
                ->constrained('contributor_roles')
                ->restrictOnDelete();
            $table->foreignId('locale_id')
                ->constrained('locales')
                ->restrictOnDelete();
            $table->text('label');

            $table->primary(['role_id', 'locale_id']);
        });

        Schema::create('work_editions', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->uuid('public_id')->unique();
            $table->foreignId('work_id')
                ->constrained('works')
                ->restrictOnDelete();
            $table->foreignId('locale_id')
                ->nullable()
                ->constrained('locales')
                ->restrictOnDelete();
            $table->text('publisher')->nullable();
            $table->smallInteger('publication_year')->nullable();
            $table->text('edition_label')->nullable();
            $table->foreignId('license_id')
                ->nullable()
                ->constrained('licenses')
                ->restrictOnDelete();
            $table->jsonb('identifiers')->default(DB::raw("'{}'::jsonb"));
            $table->string('state', 24)->default('draft');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['id', 'work_id']);
            $table->unique(['id', 'locale_id']);
            $table->index(['work_id', 'state']);
        });

        DB::statement(
            "ALTER TABLE work_editions ADD CONSTRAINT work_editions_state_check CHECK (state IN ('draft', 'published', 'withdrawn'))"
        );

        Schema::create('manuscripts', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('work_id')
                ->constrained('works')
                ->restrictOnDelete();
            $table->text('institution')->nullable();
            $table->text('shelfmark')->nullable();
            $table->text('digital_uri')->nullable();
            $table->text('rights_note')->nullable();
            $table->foreignId('license_id')
                ->nullable()
                ->constrained('licenses')
                ->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->index('work_id');
        });

        Schema::create('work_sections', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('work_id')
                ->constrained('works')
                ->restrictOnDelete();
            $table->foreignId('edition_id')
                ->nullable()
                ->constrained('work_editions')
                ->restrictOnDelete();
            $table->foreignId('parent_id')
                ->nullable()
                ->constrained('work_sections')
                ->restrictOnDelete();
            $table->string('section_type', 32);
            $table->text('title');
            $table->integer('sort_order')->default(0);
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->index(['work_id', 'parent_id', 'sort_order']);
        });

        DB::statement(
            'ALTER TABLE work_sections ADD CONSTRAINT work_sections_no_self_parent_check CHECK (parent_id IS NULL OR parent_id <> id)'
        );

        Schema::create('numbering_schemes', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('work_id')
                ->constrained('works')
                ->restrictOnDelete();
            $table->foreignId('edition_id')
                ->nullable()
                ->constrained('work_editions')
                ->restrictOnDelete();
            $table->string('code', 64)->unique();
            $table->text('name');
            $table->string('version', 32)->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->index('work_id');
        });

        Schema::create('source_citations', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('work_id')
                ->nullable()
                ->constrained('works')
                ->restrictOnDelete();
            $table->foreignId('edition_id')
                ->nullable()
                ->constrained('work_editions')
                ->restrictOnDelete();
            $table->foreignId('manuscript_id')
                ->nullable()
                ->constrained('manuscripts')
                ->restrictOnDelete();
            $table->foreignId('section_id')
                ->nullable()
                ->constrained('work_sections')
                ->restrictOnDelete();
            $table->string('volume', 32)->nullable();
            $table->string('page', 32)->nullable();
            $table->text('locator')->nullable();
            $table->text('url')->nullable();
            $table->text('quotation')->nullable();
            $table->foreignId('raw_record_id')
                ->nullable()
                ->constrained('raw_records')
                ->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->index(['work_id', 'edition_id']);
        });

        DB::statement(
            'ALTER TABLE work_titles ADD CONSTRAINT work_titles_citation_id_foreign FOREIGN KEY (citation_id) REFERENCES source_citations(id) ON DELETE RESTRICT'
        );

        Schema::create('work_authors', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('work_id')
                ->constrained('works')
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
            $table->string('review_state', 24)->default('draft');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['work_id', 'person_id', 'role_id']);
            $table->index(['work_id', 'credit_order']);
        });

        DB::statement(
            "ALTER TABLE work_authors ADD CONSTRAINT work_authors_review_state_check CHECK (review_state IN ('draft', 'pending_review', 'verified', 'rejected'))"
        );

        Schema::create('edition_contributors', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('edition_id')
                ->constrained('work_editions')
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
            $table->string('review_state', 24)->default('draft');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['edition_id', 'person_id', 'role_id']);
            $table->index(['edition_id', 'credit_order']);
        });

        DB::statement(
            "ALTER TABLE edition_contributors ADD CONSTRAINT edition_contributors_review_state_check CHECK (review_state IN ('draft', 'pending_review', 'verified', 'rejected'))"
        );

        Schema::create('work_edition_relations', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('from_edition_id')
                ->constrained('work_editions')
                ->restrictOnDelete();
            $table->foreignId('to_edition_id')
                ->constrained('work_editions')
                ->restrictOnDelete();
            $table->string('relation_type', 32);
            $table->foreignId('citation_id')
                ->nullable()
                ->constrained('source_citations')
                ->restrictOnDelete();
            $table->string('review_state', 24)->default('draft');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['from_edition_id', 'to_edition_id', 'relation_type'], 'work_edition_rel_unique');
        });

        DB::statement(
            'ALTER TABLE work_edition_relations ADD CONSTRAINT work_edition_relations_no_self_check CHECK (from_edition_id <> to_edition_id)'
        );
        DB::statement(
            "ALTER TABLE work_edition_relations ADD CONSTRAINT work_edition_relations_type_check CHECK (relation_type IN ('translation_of', 'revision_of', 'critical_edition_of', 'abridgement_of'))"
        );
        DB::statement(
            "ALTER TABLE work_edition_relations ADD CONSTRAINT work_edition_relations_review_state_check CHECK (review_state IN ('draft', 'pending_review', 'verified', 'rejected'))"
        );

        Schema::create('work_relations', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('from_work_id')
                ->constrained('works')
                ->restrictOnDelete();
            $table->foreignId('to_work_id')
                ->constrained('works')
                ->restrictOnDelete();
            $table->string('kind', 32);
            $table->foreignId('citation_id')
                ->nullable()
                ->constrained('source_citations')
                ->restrictOnDelete();
            $table->string('review_state', 24)->default('draft');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['from_work_id', 'to_work_id', 'kind']);
        });

        DB::statement(
            'ALTER TABLE work_relations ADD CONSTRAINT work_relations_no_self_check CHECK (from_work_id <> to_work_id)'
        );
        DB::statement(
            "ALTER TABLE work_relations ADD CONSTRAINT work_relations_kind_check CHECK (kind IN ('commentary_of', 'abridgement_of', 'supplement_of', 'translation_of'))"
        );
        DB::statement(
            "ALTER TABLE work_relations ADD CONSTRAINT work_relations_review_state_check CHECK (review_state IN ('draft', 'pending_review', 'verified', 'rejected'))"
        );

        // PostgreSQL integrity triggers: work_sections cycle, work_edition_relations cycle,
        // source_citations hierarchy consistency, and contributor scope enforcement.
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION prevent_work_sections_cycle()
RETURNS TRIGGER AS $$
DECLARE
    has_cycle BOOLEAN;
BEGIN
    IF NEW.parent_id IS NULL THEN
        RETURN NEW;
    END IF;

    WITH RECURSIVE ancestors AS (
        SELECT id, parent_id FROM work_sections WHERE id = NEW.parent_id
        UNION ALL
        SELECT ws.id, ws.parent_id
        FROM work_sections ws
        INNER JOIN ancestors a ON ws.id = a.parent_id
    )
    SELECT EXISTS(SELECT 1 FROM ancestors WHERE id = NEW.id) INTO has_cycle;

    IF has_cycle THEN
        RAISE EXCEPTION 'work_sections cycle detected for section %', NEW.id;
    END IF;

    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

CREATE TRIGGER work_sections_cycle_trg
BEFORE INSERT OR UPDATE OF parent_id ON work_sections
FOR EACH ROW EXECUTE FUNCTION prevent_work_sections_cycle();

CREATE OR REPLACE FUNCTION prevent_work_edition_relations_cycle()
RETURNS TRIGGER AS $$
DECLARE
    has_cycle BOOLEAN;
BEGIN
    WITH RECURSIVE chain AS (
        SELECT to_edition_id AS node_id FROM work_edition_relations WHERE from_edition_id = NEW.to_edition_id
        UNION ALL
        SELECT wer.to_edition_id
        FROM work_edition_relations wer
        INNER JOIN chain c ON wer.from_edition_id = c.node_id
    )
    SELECT (NEW.from_edition_id = NEW.to_edition_id) OR EXISTS(SELECT 1 FROM chain WHERE node_id = NEW.from_edition_id) INTO has_cycle;

    IF has_cycle THEN
        RAISE EXCEPTION 'work_edition_relations lineage cycle detected between % and %', NEW.from_edition_id, NEW.to_edition_id;
    END IF;

    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

CREATE TRIGGER work_edition_relations_cycle_trg
BEFORE INSERT OR UPDATE OF from_edition_id, to_edition_id ON work_edition_relations
FOR EACH ROW EXECUTE FUNCTION prevent_work_edition_relations_cycle();

CREATE OR REPLACE FUNCTION check_source_citations_hierarchy()
RETURNS TRIGGER AS $$
DECLARE
    edition_work BIGINT;
    manuscript_work BIGINT;
    section_work BIGINT;
BEGIN
    IF NEW.work_id IS NOT NULL AND NEW.edition_id IS NOT NULL THEN
        SELECT work_id INTO edition_work FROM work_editions WHERE id = NEW.edition_id;
        IF edition_work IS DISTINCT FROM NEW.work_id THEN
            RAISE EXCEPTION 'source_citations edition_id % does not belong to work_id %', NEW.edition_id, NEW.work_id;
        END IF;
    END IF;

    IF NEW.work_id IS NOT NULL AND NEW.manuscript_id IS NOT NULL THEN
        SELECT work_id INTO manuscript_work FROM manuscripts WHERE id = NEW.manuscript_id;
        IF manuscript_work IS DISTINCT FROM NEW.work_id THEN
            RAISE EXCEPTION 'source_citations manuscript_id % does not belong to work_id %', NEW.manuscript_id, NEW.work_id;
        END IF;
    END IF;

    IF NEW.work_id IS NOT NULL AND NEW.section_id IS NOT NULL THEN
        SELECT work_id INTO section_work FROM work_sections WHERE id = NEW.section_id;
        IF section_work IS DISTINCT FROM NEW.work_id THEN
            RAISE EXCEPTION 'source_citations section_id % does not belong to work_id %', NEW.section_id, NEW.work_id;
        END IF;
    END IF;

    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

CREATE TRIGGER source_citations_hierarchy_trg
BEFORE INSERT OR UPDATE OF work_id, edition_id, manuscript_id, section_id ON source_citations
FOR EACH ROW EXECUTE FUNCTION check_source_citations_hierarchy();

CREATE OR REPLACE FUNCTION check_contributor_role_scope()
RETURNS TRIGGER AS $$
DECLARE
    policy TEXT;
    required_scope TEXT;
BEGIN
    required_scope := TG_ARGV[0];
    SELECT scope_policy INTO policy FROM contributor_roles WHERE id = NEW.role_id;

    IF policy IS NULL OR (policy <> required_scope AND policy <> 'both') THEN
        RAISE EXCEPTION 'contributor role_id % (scope_policy=%) is invalid for % scope', NEW.role_id, policy, required_scope;
    END IF;

    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

CREATE TRIGGER work_authors_scope_trg
BEFORE INSERT OR UPDATE OF role_id ON work_authors
FOR EACH ROW EXECUTE FUNCTION check_contributor_role_scope('work');

CREATE TRIGGER edition_contributors_scope_trg
BEFORE INSERT OR UPDATE OF role_id ON edition_contributors
FOR EACH ROW EXECUTE FUNCTION check_contributor_role_scope('edition');
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TRIGGER IF EXISTS edition_contributors_scope_trg ON edition_contributors;
DROP TRIGGER IF EXISTS work_authors_scope_trg ON work_authors;
DROP FUNCTION IF EXISTS check_contributor_role_scope();
DROP TRIGGER IF EXISTS source_citations_hierarchy_trg ON source_citations;
DROP FUNCTION IF EXISTS check_source_citations_hierarchy();
DROP TRIGGER IF EXISTS work_edition_relations_cycle_trg ON work_edition_relations;
DROP FUNCTION IF EXISTS prevent_work_edition_relations_cycle();
DROP TRIGGER IF EXISTS work_sections_cycle_trg ON work_sections;
DROP FUNCTION IF EXISTS prevent_work_sections_cycle();
SQL);

        DB::statement('ALTER TABLE work_titles DROP CONSTRAINT IF EXISTS work_titles_citation_id_foreign');

        Schema::dropIfExists('work_relations');
        Schema::dropIfExists('work_edition_relations');
        Schema::dropIfExists('edition_contributors');
        Schema::dropIfExists('work_authors');
        Schema::dropIfExists('source_citations');
        Schema::dropIfExists('numbering_schemes');
        Schema::dropIfExists('work_sections');
        Schema::dropIfExists('manuscripts');
        Schema::dropIfExists('work_editions');
        Schema::dropIfExists('contributor_role_translations');
        Schema::dropIfExists('contributor_roles');
        Schema::dropIfExists('work_titles');
        Schema::dropIfExists('works');
    }
};
