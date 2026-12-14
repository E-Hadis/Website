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
        Schema::create('quran_surahs', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->uuid('public_id')->unique();
            $table->smallInteger('number')->unique();
            $table->smallInteger('canonical_verse_count');
            $table->string('revelation_type', 24)->nullable();
            $table->jsonb('metadata')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
        });

        DB::statement('ALTER TABLE quran_surahs ADD CONSTRAINT quran_surahs_number_check CHECK (number BETWEEN 1 AND 114)');
        DB::statement('ALTER TABLE quran_surahs ADD CONSTRAINT quran_surahs_verse_count_check CHECK (canonical_verse_count > 0)');
        DB::statement("ALTER TABLE quran_surahs ADD CONSTRAINT quran_surahs_revelation_type_check CHECK (revelation_type IS NULL OR revelation_type IN ('meccan', 'medinan', 'mixed', 'unknown'))");

        Schema::create('quran_surah_names', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('surah_id')
                ->constrained('quran_surahs')
                ->restrictOnDelete();
            $table->foreignId('locale_id')
                ->constrained('locales')
                ->restrictOnDelete();
            $table->text('name');
            $table->string('name_kind', 32)->default('primary');
            $table->foreignId('citation_id')
                ->nullable()
                ->constrained('source_citations')
                ->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->index(['surah_id', 'locale_id']);
        });

        DB::statement("ALTER TABLE quran_surah_names ADD CONSTRAINT quran_surah_names_kind_check CHECK (name_kind IN ('primary', 'alias', 'transliteration', 'meaning'))");
        DB::statement("CREATE UNIQUE INDEX quran_surah_names_primary_unique ON quran_surah_names (surah_id, locale_id) WHERE name_kind = 'primary'");

        Schema::create('quran_surah_descriptions', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('surah_id')
                ->constrained('quran_surahs')
                ->restrictOnDelete();
            $table->foreignId('locale_id')
                ->constrained('locales')
                ->restrictOnDelete();
            $table->text('short_text')->nullable();
            $table->text('long_text')->nullable();
            $table->foreignId('citation_id')
                ->constrained('source_citations')
                ->restrictOnDelete();
            $table->foreignId('author_id')
                ->nullable()
                ->constrained('persons')
                ->restrictOnDelete();
            $table->integer('revision')->default(1);
            $table->string('review_state', 32)->default('verified');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->index(['surah_id', 'locale_id']);
        });

        DB::statement('ALTER TABLE quran_surah_descriptions ADD CONSTRAINT quran_surah_descriptions_text_check CHECK (short_text IS NOT NULL OR long_text IS NOT NULL)');

        Schema::create('quran_numbering_schemes', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->string('code', 64)->unique();
            $table->text('label');
            $table->foreignId('citation_id')
                ->nullable()
                ->constrained('source_citations')
                ->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
        });

        Schema::create('quran_verses', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->uuid('public_id')->unique();
            $table->foreignId('surah_id')
                ->constrained('quran_surahs')
                ->restrictOnDelete();
            $table->smallInteger('verse_number');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['surah_id', 'verse_number']);
        });

        DB::statement('ALTER TABLE quran_verses ADD CONSTRAINT quran_verses_number_check CHECK (verse_number > 0)');

        Schema::create('quran_text_versions', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('source_version_id')
                ->constrained('source_versions')
                ->restrictOnDelete();
            $table->foreignId('numbering_scheme_id')
                ->constrained('quran_numbering_schemes')
                ->restrictOnDelete();
            $table->string('script', 48);
            $table->string('riwaya', 48);
            $table->string('checksum', 64);
            $table->string('review_state', 32)->default('verified');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['source_version_id', 'numbering_scheme_id', 'script', 'riwaya'], 'quran_text_versions_unique_spec');
        });

        Schema::create('quran_verse_texts', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('verse_id')
                ->constrained('quran_verses')
                ->restrictOnDelete();
            $table->foreignId('version_id')
                ->constrained('quran_text_versions')
                ->restrictOnDelete();
            $table->text('exact_text');
            $table->text('normalized_search_text');
            $table->string('checksum', 64);
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['verse_id', 'version_id']);
            // Composite unique target for quran_division_segments(verse_text_id, text_version_id) in TASK-0304.
            $table->unique(['id', 'version_id'], 'quran_verse_texts_id_version_unique');
        });

        Schema::create('quran_alternate_verse_refs', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('numbering_scheme_id')
                ->constrained('quran_numbering_schemes')
                ->restrictOnDelete();
            $table->foreignId('surah_id')
                ->constrained('quran_surahs')
                ->restrictOnDelete();
            $table->string('external_verse_number', 32);
            $table->foreignId('citation_id')
                ->nullable()
                ->constrained('source_citations')
                ->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['numbering_scheme_id', 'surah_id', 'external_verse_number'], 'quran_alt_refs_scheme_surah_ext_unique');
        });

        Schema::create('quran_verse_ref_segments', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('alternate_ref_id')
                ->constrained('quran_alternate_verse_refs')
                ->restrictOnDelete();
            $table->foreignId('verse_text_id')
                ->constrained('quran_verse_texts')
                ->restrictOnDelete();
            $table->smallInteger('ordinal')->default(0);
            $table->integer('start_offset')->nullable();
            $table->integer('end_offset')->nullable();
            $table->string('offset_convention', 32)->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['alternate_ref_id', 'ordinal']);
        });

        OutboxTriggerInstaller::install('quran_surahs', 'quran_surah', 'id');
        OutboxTriggerInstaller::install('quran_surah_names', 'quran_surah', 'surah_id');
        OutboxTriggerInstaller::install('quran_verses', 'quran_surah', 'surah_id');
        OutboxTriggerInstaller::install('quran_verse_texts', 'quran_verse_text', 'id');
    }

    public function down(): void
    {
        foreach (['quran_verse_texts', 'quran_verses', 'quran_surah_names', 'quran_surahs'] as $t) {
            if (Schema::hasTable($t)) {
                OutboxTriggerInstaller::uninstall($t);
            }
        }

        Schema::dropIfExists('quran_verse_ref_segments');
        Schema::dropIfExists('quran_alternate_verse_refs');
        Schema::dropIfExists('quran_verse_texts');
        Schema::dropIfExists('quran_text_versions');
        Schema::dropIfExists('quran_verses');
        Schema::dropIfExists('quran_numbering_schemes');
        Schema::dropIfExists('quran_surah_descriptions');
        Schema::dropIfExists('quran_surah_names');
        Schema::dropIfExists('quran_surahs');
    }
};
