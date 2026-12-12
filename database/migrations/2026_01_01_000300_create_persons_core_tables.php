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
        Schema::create('persons', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->uuid('public_id')->unique();
            $table->text('canonical_name_ar')->nullable();
            $table->text('display_name_fallback');
            $table->boolean('is_stub')->default(false);
            $table->string('birth_date_summary', 128)->nullable();
            $table->string('death_date_summary', 128)->nullable();
            $table->string('identity_state', 32)->default('unverified');
            $table->foreignId('raw_record_id')
                ->nullable()
                ->constrained('raw_records')
                ->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->index('identity_state');
            $table->index('is_stub');
        });

        DB::statement(
            "ALTER TABLE persons ADD CONSTRAINT persons_identity_state_check CHECK (identity_state IN ('stub', 'unverified', 'verified', 'merged', 'split', 'withdrawn'))"
        );

        Schema::create('person_names', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('person_id')
                ->constrained('persons')
                ->restrictOnDelete();
            $table->foreignId('locale_id')
                ->nullable()
                ->constrained('locales')
                ->restrictOnDelete();
            $table->text('name');
            $table->text('normalized_name');
            $table->string('name_type', 32)->default('known');
            // FK to source_citations is added in TASK-0108 once source_citations table exists.
            $table->unsignedBigInteger('citation_id')->nullable();
            $table->foreignId('raw_record_id')
                ->nullable()
                ->constrained('raw_records')
                ->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->index(['person_id', 'locale_id', 'name_type']);
            $table->index('normalized_name');
        });

        DB::statement(
            "ALTER TABLE person_names ADD CONSTRAINT person_names_name_type_check CHECK (name_type IN ('primary', 'known', 'kunya', 'nisba', 'laqab', 'alias', 'transliteration'))"
        );

        Schema::create('person_role_types', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->string('code', 48)->unique();
            $table->string('state', 24)->default('active');
            $table->timestampTz('created_at')->useCurrent();
        });

        DB::statement(
            "ALTER TABLE person_role_types ADD CONSTRAINT person_role_types_state_check CHECK (state IN ('active', 'deprecated'))"
        );

        Schema::create('person_role_type_translations', function (Blueprint $table): void {
            $table->foreignId('role_type_id')
                ->constrained('person_role_types')
                ->restrictOnDelete();
            $table->foreignId('locale_id')
                ->constrained('locales')
                ->restrictOnDelete();
            $table->text('label');

            $table->primary(['role_type_id', 'locale_id']);
        });

        Schema::create('person_roles', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('person_id')
                ->constrained('persons')
                ->restrictOnDelete();
            $table->foreignId('role_type_id')
                ->constrained('person_role_types')
                ->restrictOnDelete();
            // FK to source_citations is added in TASK-0108 once source_citations table exists.
            $table->unsignedBigInteger('citation_id')->nullable();
            $table->foreignId('raw_record_id')
                ->nullable()
                ->constrained('raw_records')
                ->restrictOnDelete();
            $table->string('review_state', 24)->default('draft');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->index(['role_type_id', 'person_id']);
        });

        DB::statement(
            "ALTER TABLE person_roles ADD CONSTRAINT person_roles_review_state_check CHECK (review_state IN ('draft', 'pending_review', 'verified', 'rejected'))"
        );
        DB::statement(
            'CREATE UNIQUE INDEX person_roles_with_citation_unique_idx ON person_roles (person_id, role_type_id, citation_id) WHERE citation_id IS NOT NULL'
        );
        DB::statement(
            'CREATE UNIQUE INDEX person_roles_null_citation_unique_idx ON person_roles (person_id, role_type_id) WHERE citation_id IS NULL'
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('person_roles');
        Schema::dropIfExists('person_role_type_translations');
        Schema::dropIfExists('person_role_types');
        Schema::dropIfExists('person_names');
        Schema::dropIfExists('persons');
    }
};
