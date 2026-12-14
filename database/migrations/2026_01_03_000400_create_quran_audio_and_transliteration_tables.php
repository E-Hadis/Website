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
        Schema::create('quran_qiraat', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->string('code', 64)->unique();
            $table->text('original_name');
            $table->foreignId('citation_id')
                ->nullable()
                ->constrained('source_citations')
                ->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
        });

        Schema::create('quran_riwayat', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('qiraat_id')
                ->constrained('quran_qiraat')
                ->restrictOnDelete();
            $table->string('code', 64)->unique();
            $table->text('original_name');
            $table->string('text_version_riwaya_code', 48);
            $table->foreignId('citation_id')
                ->nullable()
                ->constrained('source_citations')
                ->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
        });

        Schema::create('quran_recitations', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->uuid('public_id')->unique();
            $table->foreignId('reciter_id')
                ->constrained('persons')
                ->restrictOnDelete();
            $table->foreignId('riwaya_id')
                ->constrained('quran_riwayat')
                ->restrictOnDelete();
            $table->foreignId('text_version_id')
                ->constrained('quran_text_versions')
                ->restrictOnDelete();
            $table->string('style_code', 32)->default('murattal');
            $table->string('recording_edition', 128)->nullable();
            $table->foreignId('source_version_id')
                ->nullable()
                ->constrained('source_versions')
                ->restrictOnDelete();
            $table->foreignId('license_id')
                ->constrained('licenses')
                ->restrictOnDelete();
            $table->string('review_state', 32)->default('verified');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->index(['reciter_id', 'riwaya_id', 'review_state']);
        });

        DB::statement("ALTER TABLE quran_recitations ADD CONSTRAINT quran_recitations_style_check CHECK (style_code IN ('murattal', 'mujawwad', 'muallim'))");

        Schema::create('media_assets', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->uuid('public_id')->unique();
            $table->char('sha256', 64);
            $table->text('storage_key')->nullable();
            $table->text('original_url')->nullable();
            $table->string('mime_type', 128);
            $table->bigInteger('byte_size')->nullable();
            $table->integer('duration_ms')->nullable();
            $table->integer('bitrate')->nullable();
            $table->foreignId('license_id')
                ->constrained('licenses')
                ->restrictOnDelete();
            $table->foreignId('source_version_id')
                ->nullable()
                ->constrained('source_versions')
                ->restrictOnDelete();
            $table->string('rights_state', 32);
            $table->string('review_state', 32)->default('verified');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->index(['sha256']);
            $table->index(['rights_state', 'review_state']);
        });

        DB::statement("ALTER TABLE media_assets ADD CONSTRAINT media_assets_rights_state_check CHECK (rights_state IN ('verified_mirror', 'link_only', 'restricted', 'withdrawn'))");
        DB::statement('ALTER TABLE media_assets ADD CONSTRAINT media_assets_location_check CHECK (num_nonnulls(storage_key, original_url) >= 1)');
        DB::statement('ALTER TABLE media_assets ADD CONSTRAINT media_assets_metrics_check CHECK ((byte_size IS NULL OR byte_size >= 0) AND (duration_ms IS NULL OR duration_ms > 0) AND (bitrate IS NULL OR bitrate > 0))');

        Schema::create('quran_surah_audio', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('recitation_id')
                ->constrained('quran_recitations')
                ->restrictOnDelete();
            $table->foreignId('surah_id')
                ->constrained('quran_surahs')
                ->restrictOnDelete();
            $table->foreignId('media_asset_id')
                ->constrained('media_assets')
                ->restrictOnDelete();
            $table->integer('revision')->default(1);
            $table->string('state', 24)->default('active');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['recitation_id', 'surah_id', 'revision']);
        });

        DB::statement("ALTER TABLE quran_surah_audio ADD CONSTRAINT quran_surah_audio_state_check CHECK (state IN ('active', 'superseded', 'withdrawn', 'draft'))");
        DB::statement('ALTER TABLE quran_surah_audio ADD CONSTRAINT quran_surah_audio_revision_check CHECK (revision > 0)');
        DB::statement("CREATE UNIQUE INDEX quran_surah_audio_active_unique ON quran_surah_audio (recitation_id, surah_id) WHERE state = 'active'");

        Schema::create('quran_verse_audio', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('recitation_id')
                ->constrained('quran_recitations')
                ->restrictOnDelete();
            $table->foreignId('verse_text_id')
                ->constrained('quran_verse_texts')
                ->restrictOnDelete();
            $table->foreignId('media_asset_id')
                ->constrained('media_assets')
                ->restrictOnDelete();
            $table->integer('revision')->default(1);
            $table->string('state', 24)->default('active');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['recitation_id', 'verse_text_id', 'revision']);
        });

        DB::statement("ALTER TABLE quran_verse_audio ADD CONSTRAINT quran_verse_audio_state_check CHECK (state IN ('active', 'superseded', 'withdrawn', 'draft'))");
        DB::statement('ALTER TABLE quran_verse_audio ADD CONSTRAINT quran_verse_audio_revision_check CHECK (revision > 0)');
        DB::statement("CREATE UNIQUE INDEX quran_verse_audio_active_unique ON quran_verse_audio (recitation_id, verse_text_id) WHERE state = 'active'");

        Schema::create('quran_audio_timings', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('surah_audio_id')
                ->constrained('quran_surah_audio')
                ->restrictOnDelete();
            $table->foreignId('verse_text_id')
                ->constrained('quran_verse_texts')
                ->restrictOnDelete();
            $table->integer('ordinal');
            $table->integer('start_ms');
            $table->integer('end_ms');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['surah_audio_id', 'ordinal']);
            $table->index(['verse_text_id']);
        });

        DB::statement('ALTER TABLE quran_audio_timings ADD CONSTRAINT quran_audio_timings_ordinal_check CHECK (ordinal >= 0)');
        DB::statement('ALTER TABLE quran_audio_timings ADD CONSTRAINT quran_audio_timings_range_check CHECK (0 <= start_ms AND start_ms < end_ms)');

        Schema::create('quran_word_timings', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('audio_timing_id')
                ->constrained('quran_audio_timings')
                ->restrictOnDelete();
            $table->integer('word_position');
            $table->integer('start_ms');
            $table->integer('end_ms');
            $table->string('tokenization_version', 32)->default('v1');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['audio_timing_id', 'word_position', 'tokenization_version'], 'quran_word_timings_unique');
        });

        DB::statement('ALTER TABLE quran_word_timings ADD CONSTRAINT quran_word_timings_pos_check CHECK (word_position > 0)');
        DB::statement('ALTER TABLE quran_word_timings ADD CONSTRAINT quran_word_timings_range_check CHECK (0 <= start_ms AND start_ms < end_ms)');

        Schema::create('quran_spoken_translations', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            // FK to translation_revisions(id) is attached in TASK-0310 migration.
            $table->unsignedBigInteger('translation_revision_id');
            $table->foreignId('speaker_id')
                ->nullable()
                ->constrained('persons')
                ->restrictOnDelete();
            $table->foreignId('media_asset_id')
                ->constrained('media_assets')
                ->restrictOnDelete();
            $table->integer('revision')->default(1);
            $table->string('state', 24)->default('active');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
        });

        Schema::create('transliteration_schemes', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->string('code', 64)->unique();
            $table->foreignId('locale_id')
                ->constrained('locales')
                ->restrictOnDelete();
            $table->string('script_code', 16)->default('Latn');
            $table->string('rules_version', 32)->default('v1');
            $table->text('description')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
        });

        Schema::create('quran_transliterations', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('verse_text_id')
                ->constrained('quran_verse_texts')
                ->restrictOnDelete();
            $table->foreignId('scheme_id')
                ->constrained('transliteration_schemes')
                ->restrictOnDelete();
            $table->text('text');
            $table->foreignId('author_id')
                ->nullable()
                ->constrained('persons')
                ->restrictOnDelete();
            $table->foreignId('citation_id')
                ->nullable()
                ->constrained('source_citations')
                ->restrictOnDelete();
            $table->integer('revision')->default(1);
            $table->string('review_state', 32)->default('verified');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['verse_text_id', 'scheme_id', 'revision']);
        });

        DB::statement('ALTER TABLE quran_transliterations ADD CONSTRAINT quran_transliterations_revision_check CHECK (revision > 0)');

        Schema::create('quran_surah_name_audio', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('surah_name_id')
                ->constrained('quran_surah_names')
                ->restrictOnDelete();
            $table->foreignId('media_asset_id')
                ->constrained('media_assets')
                ->restrictOnDelete();
            $table->foreignId('speaker_id')
                ->nullable()
                ->constrained('persons')
                ->restrictOnDelete();
            $table->foreignId('citation_id')
                ->nullable()
                ->constrained('source_citations')
                ->restrictOnDelete();
            $table->string('review_state', 32)->default('verified');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
        });

        OutboxTriggerInstaller::install('quran_qiraat', 'quran_audio', 'id');
        OutboxTriggerInstaller::install('quran_riwayat', 'quran_audio', 'id');
        OutboxTriggerInstaller::install('quran_recitations', 'quran_audio', 'id');
        OutboxTriggerInstaller::install('media_assets', 'media_asset', 'id');
        OutboxTriggerInstaller::install('quran_surah_audio', 'quran_audio', 'id');
        OutboxTriggerInstaller::install('quran_verse_audio', 'quran_audio', 'id');
        OutboxTriggerInstaller::install('quran_audio_timings', 'quran_audio', 'surah_audio_id');
        OutboxTriggerInstaller::install('quran_word_timings', 'quran_audio', 'audio_timing_id');
        OutboxTriggerInstaller::install('quran_spoken_translations', 'quran_audio', 'id');
        OutboxTriggerInstaller::install('transliteration_schemes', 'quran_transliteration', 'id');
        OutboxTriggerInstaller::install('quran_transliterations', 'quran_transliteration', 'id');
        OutboxTriggerInstaller::install('quran_surah_name_audio', 'quran_audio', 'id');
    }

    public function down(): void
    {
        $tables = [
            'quran_surah_name_audio',
            'quran_transliterations',
            'transliteration_schemes',
            'quran_spoken_translations',
            'quran_word_timings',
            'quran_audio_timings',
            'quran_verse_audio',
            'quran_surah_audio',
            'media_assets',
            'quran_recitations',
            'quran_riwayat',
            'quran_qiraat',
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
