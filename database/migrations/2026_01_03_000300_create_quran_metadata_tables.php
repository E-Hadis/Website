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
        Schema::create('quran_revelation_schemes', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->string('code', 64)->unique();
            $table->text('title');
            $table->foreignId('citation_id')
                ->nullable()
                ->constrained('source_citations')
                ->restrictOnDelete();
            $table->foreignId('source_version_id')
                ->nullable()
                ->constrained('source_versions')
                ->restrictOnDelete();
            $table->string('review_state', 32)->default('verified');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
        });

        Schema::create('quran_surah_revelations', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('surah_id')
                ->constrained('quran_surahs')
                ->restrictOnDelete();
            $table->foreignId('scheme_id')
                ->constrained('quran_revelation_schemes')
                ->restrictOnDelete();
            $table->smallInteger('revelation_order')->nullable();
            $table->string('revelation_type', 24);
            $table->foreignId('citation_id')
                ->nullable()
                ->constrained('source_citations')
                ->restrictOnDelete();
            $table->text('original_statement')->nullable();
            $table->string('review_state', 32)->default('verified');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['surah_id', 'scheme_id']);
        });

        DB::statement('ALTER TABLE quran_surah_revelations ADD CONSTRAINT quran_surah_revelations_order_check CHECK (revelation_order IS NULL OR revelation_order BETWEEN 1 AND 114)');
        DB::statement("ALTER TABLE quran_surah_revelations ADD CONSTRAINT quran_surah_revelations_type_check CHECK (revelation_type IN ('meccan', 'medinan', 'mixed', 'unknown'))");

        Schema::create('quran_verse_revelations', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('verse_id')
                ->constrained('quran_verses')
                ->restrictOnDelete();
            $table->foreignId('scheme_id')
                ->constrained('quran_revelation_schemes')
                ->restrictOnDelete();
            $table->string('revelation_type', 24)->nullable();
            $table->foreignId('place_id')
                ->nullable()
                ->constrained('places')
                ->restrictOnDelete();
            $table->text('chronology_note')->nullable();
            $table->foreignId('citation_id')
                ->nullable()
                ->constrained('source_citations')
                ->restrictOnDelete();
            $table->string('review_state', 32)->default('verified');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->index(['verse_id', 'scheme_id']);
        });

        DB::statement("ALTER TABLE quran_verse_revelations ADD CONSTRAINT quran_verse_revelations_type_check CHECK (revelation_type IS NULL OR revelation_type IN ('meccan', 'medinan', 'unknown'))");

        Schema::create('quran_revelation_events', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('citation_id')
                ->nullable()
                ->constrained('source_citations')
                ->restrictOnDelete();
            $table->text('original_text');
            $table->foreignId('attributed_person_id')
                ->nullable()
                ->constrained('persons')
                ->restrictOnDelete();
            $table->string('review_state', 32)->default('verified');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
        });

        Schema::create('quran_revelation_event_verses', function (Blueprint $table): void {
            $table->foreignId('event_id')
                ->constrained('quran_revelation_events')
                ->restrictOnDelete();
            $table->foreignId('verse_id')
                ->constrained('quran_verses')
                ->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->primary(['event_id', 'verse_id']);
            $table->index(['verse_id', 'event_id']);
        });

        Schema::create('quran_surah_counts', function (Blueprint $table): void {
            $table->foreignId('surah_id')
                ->constrained('quran_surahs')
                ->restrictOnDelete();
            $table->foreignId('numbering_scheme_id')
                ->constrained('quran_numbering_schemes')
                ->restrictOnDelete();
            $table->smallInteger('verse_count');
            $table->foreignId('citation_id')
                ->nullable()
                ->constrained('source_citations')
                ->restrictOnDelete();
            $table->foreignId('source_version_id')
                ->nullable()
                ->constrained('source_versions')
                ->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->primary(['surah_id', 'numbering_scheme_id']);
        });

        DB::statement('ALTER TABLE quran_surah_counts ADD CONSTRAINT quran_surah_counts_positive_check CHECK (verse_count > 0)');

        Schema::create('quran_mushaf_layouts', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->string('code', 64)->unique();
            $table->foreignId('edition_id')
                ->nullable()
                ->constrained('work_editions')
                ->restrictOnDelete();
            $table->foreignId('text_version_id')
                ->constrained('quran_text_versions')
                ->restrictOnDelete();
            $table->foreignId('citation_id')
                ->nullable()
                ->constrained('source_citations')
                ->restrictOnDelete();
            $table->foreignId('source_version_id')
                ->nullable()
                ->constrained('source_versions')
                ->restrictOnDelete();
            $table->string('review_state', 32)->default('verified');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['id', 'text_version_id'], 'quran_mushaf_layouts_id_tv_unique');
        });

        Schema::create('quran_division_types', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->string('code', 32)->unique();
            $table->jsonb('localized_labels')->default(DB::raw("'{}'::jsonb"));
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
        });

        DB::statement("ALTER TABLE quran_division_types ADD CONSTRAINT quran_division_types_code_check CHECK (code IN ('juz', 'hizb', 'rub_al_hizb', 'manzil', 'ruku', 'page'))");

        Schema::create('quran_divisions', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('layout_id')
                ->constrained('quran_mushaf_layouts')
                ->restrictOnDelete();
            $table->foreignId('type_id')
                ->constrained('quran_division_types')
                ->restrictOnDelete();
            $table->integer('number');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['layout_id', 'type_id', 'number']);
            $table->unique(['id', 'layout_id'], 'quran_divisions_id_layout_unique');
        });

        DB::statement('ALTER TABLE quran_divisions ADD CONSTRAINT quran_divisions_number_check CHECK (number > 0)');

        Schema::create('quran_division_segments', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->unsignedBigInteger('division_id');
            $table->unsignedBigInteger('layout_id');
            $table->unsignedBigInteger('text_version_id');
            $table->unsignedBigInteger('verse_text_id');
            $table->integer('ordinal');
            $table->integer('start_offset')->nullable();
            $table->integer('end_offset')->nullable();
            $table->string('offset_convention', 32)->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['division_id', 'ordinal']);
            $table->index(['verse_text_id']);
        });

        DB::statement('ALTER TABLE quran_division_segments ADD CONSTRAINT quran_div_seg_division_layout_fk FOREIGN KEY (division_id, layout_id) REFERENCES quran_divisions (id, layout_id) ON DELETE RESTRICT');
        DB::statement('ALTER TABLE quran_division_segments ADD CONSTRAINT quran_div_seg_layout_tv_fk FOREIGN KEY (layout_id, text_version_id) REFERENCES quran_mushaf_layouts (id, text_version_id) ON DELETE RESTRICT');
        DB::statement('ALTER TABLE quran_division_segments ADD CONSTRAINT quran_div_seg_vtext_tv_fk FOREIGN KEY (verse_text_id, text_version_id) REFERENCES quran_verse_texts (id, version_id) ON DELETE RESTRICT');
        DB::statement('ALTER TABLE quran_division_segments ADD CONSTRAINT quran_div_seg_ordinal_check CHECK (ordinal >= 0)');
        DB::statement("ALTER TABLE quran_division_segments ADD CONSTRAINT quran_div_seg_offset_conv_check CHECK (offset_convention IS NULL OR offset_convention IN ('utf8_byte', 'unicode_codepoint', 'utf16_unit'))");
        DB::statement('ALTER TABLE quran_division_segments ADD CONSTRAINT quran_div_seg_offsets_check CHECK ((start_offset IS NULL AND end_offset IS NULL AND offset_convention IS NULL) OR (start_offset IS NOT NULL AND end_offset IS NOT NULL AND start_offset >= 0 AND start_offset < end_offset AND offset_convention IS NOT NULL))');

        Schema::create('quran_sajdah_markers', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('verse_id')
                ->constrained('quran_verses')
                ->restrictOnDelete();
            $table->foreignId('layout_id')
                ->nullable()
                ->constrained('quran_mushaf_layouts')
                ->restrictOnDelete();
            $table->foreignId('citation_id')
                ->nullable()
                ->constrained('source_citations')
                ->restrictOnDelete();
            $table->string('classification', 24)->nullable();
            $table->string('review_state', 32)->default('verified');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->index(['verse_id', 'layout_id']);
        });

        DB::statement("ALTER TABLE quran_sajdah_markers ADD CONSTRAINT quran_sajdah_classification_check CHECK (classification IS NULL OR classification IN ('obligatory', 'recommended', 'disputed'))");

        Schema::create('quran_corpus_statistics', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('text_version_id')
                ->constrained('quran_text_versions')
                ->restrictOnDelete();
            $table->foreignId('numbering_scheme_id')
                ->constrained('quran_numbering_schemes')
                ->restrictOnDelete();
            $table->integer('revision');
            $table->smallInteger('surah_count');
            $table->integer('verse_count');
            $table->integer('word_count')->nullable();
            $table->integer('letter_count')->nullable();
            $table->string('counting_method', 64);
            $table->foreignId('source_version_id')
                ->nullable()
                ->constrained('source_versions')
                ->restrictOnDelete();
            $table->timestampTz('calculated_at')->useCurrent();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['text_version_id', 'numbering_scheme_id', 'revision'], 'quran_corpus_stats_unique');
        });

        DB::statement('ALTER TABLE quran_corpus_statistics ADD CONSTRAINT quran_corpus_stats_positive_check CHECK (revision > 0 AND surah_count > 0 AND verse_count > 0 AND (word_count IS NULL OR word_count > 0) AND (letter_count IS NULL OR letter_count > 0))');

        OutboxTriggerInstaller::install('quran_revelation_schemes', 'quran_metadata', 'id');
        OutboxTriggerInstaller::install('quran_surah_revelations', 'quran_metadata', 'scheme_id');
        OutboxTriggerInstaller::install('quran_verse_revelations', 'quran_metadata', 'scheme_id');
        OutboxTriggerInstaller::install('quran_revelation_events', 'quran_metadata', 'id');
        OutboxTriggerInstaller::install('quran_revelation_event_verses', 'quran_metadata', 'event_id');
        OutboxTriggerInstaller::install('quran_surah_counts', 'quran_metadata', 'numbering_scheme_id');
        OutboxTriggerInstaller::install('quran_mushaf_layouts', 'quran_metadata', 'id');
        OutboxTriggerInstaller::install('quran_division_types', 'quran_metadata', 'id');
        OutboxTriggerInstaller::install('quran_divisions', 'quran_metadata', 'layout_id');
        OutboxTriggerInstaller::install('quran_division_segments', 'quran_metadata', 'layout_id');
        OutboxTriggerInstaller::install('quran_sajdah_markers', 'quran_metadata', 'id');
        OutboxTriggerInstaller::install('quran_corpus_statistics', 'quran_metadata', 'id');
    }

    public function down(): void
    {
        $tables = [
            'quran_corpus_statistics',
            'quran_sajdah_markers',
            'quran_division_segments',
            'quran_divisions',
            'quran_division_types',
            'quran_mushaf_layouts',
            'quran_surah_counts',
            'quran_revelation_event_verses',
            'quran_revelation_events',
            'quran_verse_revelations',
            'quran_surah_revelations',
            'quran_revelation_schemes',
        ];

        foreach ($tables as $t) {
            if (Schema::hasTable($t)) {
                OutboxTriggerInstaller::uninstall($t);
            }
        }

        foreach ($tables as $t) {
            Schema::dropIfExists($t);
        }
    }
};
