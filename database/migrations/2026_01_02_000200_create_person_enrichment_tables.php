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
        Schema::create('person_biographies', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('person_id')
                ->constrained('persons')
                ->restrictOnDelete();
            $table->foreignId('locale_id')
                ->nullable()
                ->constrained('locales')
                ->restrictOnDelete();
            $table->text('text');
            $table->foreignId('citation_id')
                ->nullable()
                ->constrained('source_citations')
                ->restrictOnDelete();
            $table->foreignId('raw_record_id')
                ->nullable()
                ->constrained('raw_records')
                ->restrictOnDelete();
            $table->integer('revision')->default(1);
            $table->string('review_state', 32)->default('imported_unverified');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->index(['person_id', 'locale_id', 'revision']);
        });

        DB::statement('ALTER TABLE person_biographies ADD CONSTRAINT person_biographies_revision_check CHECK (revision > 0)');
        DB::statement("ALTER TABLE person_biographies ADD CONSTRAINT person_biographies_review_state_check CHECK (review_state IN ('draft', 'verified', 'imported_unverified', 'rejected'))");

        Schema::create('person_date_assertions', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('person_id')
                ->constrained('persons')
                ->restrictOnDelete();
            $table->string('event', 24);
            $table->string('calendar', 24)->default('hijri');
            $table->integer('year_from')->nullable();
            $table->integer('year_to')->nullable();
            $table->smallInteger('month_val')->nullable();
            $table->smallInteger('day_val')->nullable();
            $table->text('raw_text')->nullable();
            $table->string('precision', 24)->default('year');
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

            $table->index(['person_id', 'event']);
        });

        DB::statement("ALTER TABLE person_date_assertions ADD CONSTRAINT person_date_assertions_event_check CHECK (event IN ('birth', 'death', 'flourished'))");
        DB::statement("ALTER TABLE person_date_assertions ADD CONSTRAINT person_date_assertions_calendar_check CHECK (calendar IN ('hijri', 'gregorian', 'unknown'))");
        DB::statement("ALTER TABLE person_date_assertions ADD CONSTRAINT person_date_assertions_precision_check CHECK (precision IN ('exact', 'year', 'decade', 'century', 'approximate', 'unknown'))");
        DB::statement('ALTER TABLE person_date_assertions ADD CONSTRAINT person_date_assertions_nonempty_check CHECK (year_from IS NOT NULL OR year_to IS NOT NULL OR raw_text IS NOT NULL)');

        Schema::create('places', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('parent_id')
                ->nullable()
                ->constrained('places')
                ->restrictOnDelete();
            $table->jsonb('external_ids')->nullable();
            $table->text('name');
            $table->decimal('latitude', 9, 6)->nullable();
            $table->decimal('longitude', 9, 6)->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->index('parent_id');
            $table->unique('name');
        });

        DB::statement('ALTER TABLE places ADD CONSTRAINT places_no_self_parent_check CHECK (parent_id IS NULL OR parent_id <> id)');
        DB::statement('CREATE INDEX places_external_ids_gin_idx ON places USING GIN (external_ids)');

        Schema::create('person_places', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('person_id')
                ->constrained('persons')
                ->restrictOnDelete();
            $table->foreignId('place_id')
                ->constrained('places')
                ->restrictOnDelete();
            $table->string('relation_type', 24);
            $table->foreignId('citation_id')
                ->nullable()
                ->constrained('source_citations')
                ->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['person_id', 'place_id', 'relation_type']);
            $table->index(['place_id', 'relation_type']);
        });

        DB::statement("ALTER TABLE person_places ADD CONSTRAINT person_places_relation_type_check CHECK (relation_type IN ('birthplace', 'deathplace', 'residence', 'nisbah', 'travel'))");

        Schema::create('person_relationships', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('from_person_id')
                ->constrained('persons')
                ->restrictOnDelete();
            $table->foreignId('to_person_id')
                ->constrained('persons')
                ->restrictOnDelete();
            $table->string('relationship_type', 24);
            $table->text('evidence')->nullable();
            $table->string('origin', 24)->default('biographical');
            $table->foreignId('citation_id')
                ->nullable()
                ->constrained('source_citations')
                ->restrictOnDelete();
            $table->string('review_state', 32)->default('imported_unverified');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->index(['from_person_id', 'relationship_type']);
            $table->index(['to_person_id', 'relationship_type']);
        });

        DB::statement('ALTER TABLE person_relationships ADD CONSTRAINT person_relationships_no_self_link_check CHECK (from_person_id <> to_person_id)');
        DB::statement("ALTER TABLE person_relationships ADD CONSTRAINT person_relationships_type_check CHECK (relationship_type IN ('teacher', 'student', 'parent', 'sibling', 'spouse', 'contemporary'))");
        DB::statement("ALTER TABLE person_relationships ADD CONSTRAINT person_relationships_origin_check CHECK (origin IN ('biographical', 'isnad_derived'))");
        DB::statement("ALTER TABLE person_relationships ADD CONSTRAINT person_relationships_review_state_check CHECK (review_state IN ('draft', 'verified', 'imported_unverified', 'rejected'))");

        Schema::create('person_identity_candidates', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('person_a_id')
                ->constrained('persons')
                ->restrictOnDelete();
            $table->foreignId('person_b_id')
                ->constrained('persons')
                ->restrictOnDelete();
            $table->decimal('confidence', 5, 4);
            $table->jsonb('evidence');
            $table->string('decision', 24)->default('pending');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['person_a_id', 'person_b_id']);
            $table->index('decision');
        });

        DB::statement('ALTER TABLE person_identity_candidates ADD CONSTRAINT person_identity_candidates_ordered_pair_check CHECK (person_a_id < person_b_id)');
        DB::statement('ALTER TABLE person_identity_candidates ADD CONSTRAINT person_identity_candidates_confidence_check CHECK (confidence >= 0 AND confidence <= 1)');
        DB::statement("ALTER TABLE person_identity_candidates ADD CONSTRAINT person_identity_candidates_decision_check CHECK (decision IN ('pending', 'merged', 'rejected_distinct'))");

        // Attach canonical outbox triggers to public-facing enrichment tables (NOT person_identity_candidates).
        OutboxTriggerInstaller::install('person_biographies', 'person', 'person_id');
        OutboxTriggerInstaller::install('person_date_assertions', 'person', 'person_id');
        OutboxTriggerInstaller::install('places', 'place', 'id');
        OutboxTriggerInstaller::install('person_places', 'person', 'person_id');
        OutboxTriggerInstaller::install('person_relationships', 'person', 'from_person_id');
    }

    public function down(): void
    {
        foreach (['person_relationships', 'person_places', 'places', 'person_date_assertions', 'person_biographies'] as $t) {
            if (Schema::hasTable($t)) {
                OutboxTriggerInstaller::uninstall($t);
            }
        }

        Schema::dropIfExists('person_identity_candidates');
        Schema::dropIfExists('person_relationships');
        Schema::dropIfExists('person_places');
        Schema::dropIfExists('places');
        Schema::dropIfExists('person_date_assertions');
        Schema::dropIfExists('person_biographies');
    }
};
