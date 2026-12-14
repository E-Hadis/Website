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
        DB::statement('CREATE SEQUENCE IF NOT EXISTS hadith_global_number_seq START WITH 1 INCREMENT BY 1');

        Schema::create('hadiths', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->uuid('public_id')->unique();
            $table->string('global_number', 32)->unique();
            $table->unsignedBigInteger('preferred_text_id')->nullable();
            $table->string('state', 24)->default('published');
            $table->string('completeness', 32)->default('partial');
            $table->integer('revision')->default(1);
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->index('state');
        });

        DB::statement("ALTER TABLE hadiths ADD CONSTRAINT hadiths_state_check CHECK (state IN ('published', 'draft', 'staging_no_text', 'withdrawn'))");
        DB::statement('ALTER TABLE hadiths ADD CONSTRAINT hadiths_revision_check CHECK (revision > 0)');

        Schema::create('hadith_texts', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('language_id')
                ->nullable()
                ->constrained('locales')
                ->restrictOnDelete();
            $table->text('original_text');
            $table->text('normalized_text');
            $table->char('sha256', 64);
            $table->string('text_kind', 32)->default('full_matn');
            $table->integer('revision')->default(1);
            $table->foreignId('supersedes_id')
                ->nullable()
                ->constrained('hadith_texts')
                ->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();

            $table->index(['sha256', 'language_id']);
        });

        DB::statement("ALTER TABLE hadith_texts ADD CONSTRAINT hadith_texts_kind_check CHECK (text_kind IN ('full_matn', 'excerpt', 'sanad_plus_matn', 'variant'))");
        DB::statement('ALTER TABLE hadith_texts ADD CONSTRAINT hadith_texts_revision_check CHECK (revision > 0)');

        DB::statement(
            'ALTER TABLE hadiths ADD CONSTRAINT hadiths_preferred_text_id_foreign FOREIGN KEY (preferred_text_id) REFERENCES hadith_texts(id) ON DELETE RESTRICT DEFERRABLE INITIALLY DEFERRED'
        );

        Schema::create('hadith_narrations', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->uuid('public_id')->unique();
            $table->foreignId('citation_id')
                ->nullable()
                ->constrained('source_citations')
                ->restrictOnDelete();
            $table->string('source_entry_key', 128);
            $table->foreignId('attributed_person_id')
                ->nullable()
                ->constrained('persons')
                ->restrictOnDelete();
            $table->unsignedBigInteger('attribution_type_id')->nullable();
            $table->text('full_original_text')->nullable();
            $table->foreignId('raw_record_id')
                ->constrained('raw_records')
                ->restrictOnDelete();
            $table->string('state', 24)->default('published');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->index('attributed_person_id');
            $table->index('raw_record_id');
            $table->index('source_entry_key');
        });

        DB::statement('ALTER TABLE hadith_narrations ADD CONSTRAINT hadith_narrations_text_or_citation_check CHECK (full_original_text IS NOT NULL OR citation_id IS NOT NULL)');
        DB::statement("ALTER TABLE hadith_narrations ADD CONSTRAINT hadith_narrations_state_check CHECK (state IN ('published', 'draft', 'staging_no_text', 'withdrawn'))");

        Schema::create('narration_texts', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('narration_id')
                ->constrained('hadith_narrations')
                ->restrictOnDelete();
            $table->foreignId('text_id')
                ->constrained('hadith_texts')
                ->restrictOnDelete();
            $table->string('role', 32)->default('primary_matn');
            $table->integer('ordinal')->default(0);
            $table->jsonb('source_offsets')->nullable();
            $table->string('offset_convention', 32)->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['narration_id', 'ordinal', 'role']);
            $table->index('text_id');
        });

        DB::statement('ALTER TABLE narration_texts ADD CONSTRAINT narration_texts_ordinal_check CHECK (ordinal >= 0)');
        DB::statement("ALTER TABLE narration_texts ADD CONSTRAINT narration_texts_role_check CHECK (role IN ('primary_matn', 'sanad_segment', 'combined', 'variant'))");
        DB::statement("ALTER TABLE narration_texts ADD CONSTRAINT narration_texts_offset_convention_check CHECK (offset_convention IS NULL OR offset_convention IN ('utf8_bytes', 'unicode_codepoints', 'utf16_code_units'))");
        DB::statement('ALTER TABLE narration_texts ADD CONSTRAINT narration_texts_offsets_require_convention_check CHECK (source_offsets IS NULL OR offset_convention IS NOT NULL)');

        Schema::create('hadith_group_members', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('hadith_id')
                ->constrained('hadiths')
                ->restrictOnDelete();
            $table->foreignId('narration_id')
                ->constrained('hadith_narrations')
                ->restrictOnDelete();
            $table->string('relation_type', 32)->default('candidate_member');
            $table->text('evidence')->nullable();
            $table->string('review_state', 24)->default('candidate');
            $table->jsonb('provenance')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['hadith_id', 'narration_id']);
            $table->index(['narration_id', 'hadith_id']);
        });

        DB::statement("ALTER TABLE hadith_group_members ADD CONSTRAINT hadith_group_members_relation_type_check CHECK (relation_type IN ('canonical_member', 'source_narration', 'candidate_member'))");
        DB::statement("ALTER TABLE hadith_group_members ADD CONSTRAINT hadith_group_members_review_state_check CHECK (review_state IN ('verified', 'candidate', 'draft'))");

        Schema::create('hadith_references', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('narration_id')
                ->constrained('hadith_narrations')
                ->restrictOnDelete();
            $table->foreignId('numbering_scheme_id')
                ->constrained('numbering_schemes')
                ->restrictOnDelete();
            $table->string('reference_text', 128);
            $table->string('volume', 32)->nullable();
            $table->string('page', 32)->nullable();
            $table->text('bab')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->index(['numbering_scheme_id', 'reference_text']);
            $table->index('narration_id');
        });

        Schema::create('entity_redirects', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->string('entity_type', 32);
            $table->uuid('old_public_id');
            $table->uuid('replacement_id')->nullable();
            $table->string('action', 24);
            $table->text('reason');
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['entity_type', 'old_public_id']);
        });

        DB::statement("ALTER TABLE entity_redirects ADD CONSTRAINT entity_redirects_entity_type_check CHECK (entity_type IN ('hadith', 'narration', 'person', 'work', 'topic'))");
        DB::statement("ALTER TABLE entity_redirects ADD CONSTRAINT entity_redirects_action_check CHECK (action IN ('merge', 'split', 'withdraw', 'tombstone'))");

        OutboxTriggerInstaller::install('hadiths', 'hadith', 'id');
        OutboxTriggerInstaller::install('hadith_texts', 'hadith_text', 'id');
        OutboxTriggerInstaller::install('hadith_narrations', 'narration', 'id');
        OutboxTriggerInstaller::install('hadith_group_members', 'hadith', 'hadith_id');
        OutboxTriggerInstaller::install('entity_redirects', 'entity_redirect', 'id');
    }

    public function down(): void
    {
        foreach (['entity_redirects', 'hadith_group_members', 'hadith_narrations', 'hadith_texts', 'hadiths'] as $t) {
            if (Schema::hasTable($t)) {
                OutboxTriggerInstaller::uninstall($t);
            }
        }

        if (Schema::hasTable('hadiths')) {
            DB::statement('ALTER TABLE hadiths DROP CONSTRAINT IF EXISTS hadiths_preferred_text_id_foreign');
        }

        Schema::dropIfExists('entity_redirects');
        Schema::dropIfExists('hadith_references');
        Schema::dropIfExists('hadith_group_members');
        Schema::dropIfExists('narration_texts');
        Schema::dropIfExists('hadith_narrations');
        Schema::dropIfExists('hadith_texts');
        Schema::dropIfExists('hadiths');

        DB::statement('DROP SEQUENCE IF EXISTS hadith_global_number_seq');
    }
};
