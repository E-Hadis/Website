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
        // TASK-0701: Tafsir & Commentary (multi-verse without duplication, native vs translation distinction)
        Schema::create('tafsir_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('work_id')->constrained('works')->restrictOnDelete();
            $table->foreignId('edition_id')->nullable()->constrained('work_editions')->nullOnDelete();
            $table->foreignId('locale_id')->constrained('locales')->restrictOnDelete();
            $table->string('title', 255)->nullable();
            $table->text('body');
            $table->string('content_hash', 64);
            $table->boolean('is_translation')->default(false);
            $table->foreignId('source_entry_id')->nullable()->constrained('tafsir_entries')->nullOnDelete();
            $table->foreignId('license_id')->constrained('licenses')->restrictOnDelete();
            $table->string('rights_state', 24)->default('approved');
            $table->timestamps();

            $table->index(['work_id', 'locale_id']);
        });

        Schema::create('tafsir_verses', function (Blueprint $table): void {
            $table->foreignId('tafsir_entry_id')->constrained('tafsir_entries')->cascadeOnDelete();
            $table->foreignId('verse_id')->constrained('quran_verses')->restrictOnDelete();
            $table->unsignedSmallInteger('sort_order')->default(0);

            $table->primary(['tafsir_entry_id', 'verse_id']);
            $table->index(['verse_id', 'tafsir_entry_id']);
        });

        Schema::create('tafsir_surahs', function (Blueprint $table): void {
            $table->foreignId('tafsir_entry_id')->constrained('tafsir_entries')->cascadeOnDelete();
            $table->foreignId('surah_id')->constrained('quran_surahs')->restrictOnDelete();

            $table->primary(['tafsir_entry_id', 'surah_id']);
            $table->index(['surah_id', 'tafsir_entry_id']);
        });

        Schema::create('commentaries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('work_id')->constrained('works')->restrictOnDelete();
            $table->foreignId('edition_id')->nullable()->constrained('work_editions')->nullOnDelete();
            $table->foreignId('locale_id')->constrained('locales')->restrictOnDelete();
            $table->string('title', 255)->nullable();
            $table->text('body');
            $table->string('content_hash', 64);
            $table->boolean('is_translation')->default(false);
            $table->foreignId('source_commentary_id')->nullable()->constrained('commentaries')->nullOnDelete();
            $table->foreignId('license_id')->constrained('licenses')->restrictOnDelete();
            $table->string('rights_state', 24)->default('approved');
            $table->timestamps();

            $table->index(['work_id', 'locale_id']);
        });

        Schema::create('commentary_targets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('commentary_id')->constrained('commentaries')->cascadeOnDelete();
            $table->foreignId('hadith_id')->nullable()->constrained('hadiths')->restrictOnDelete();
            $table->foreignId('narration_id')->nullable()->constrained('hadith_narrations')->restrictOnDelete();
            $table->foreignId('verse_id')->nullable()->constrained('quran_verses')->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();

            $table->index(['hadith_id', 'commentary_id']);
            $table->index(['narration_id', 'commentary_id']);
            $table->index(['verse_id', 'commentary_id']);
        });

        DB::statement('ALTER TABLE commentary_targets ADD CONSTRAINT commentary_targets_single_target_check CHECK (num_nonnulls(hadith_id, narration_id, verse_id) = 1)');

        // TASK-0702: Scholarly Warnings
        Schema::create('warnings', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 64);
            $table->string('severity', 24)->default('caution');
            $table->foreignId('hadith_id')->nullable()->constrained('hadiths')->restrictOnDelete();
            $table->foreignId('narration_id')->nullable()->constrained('hadith_narrations')->restrictOnDelete();
            $table->foreignId('verse_id')->nullable()->constrained('quran_verses')->restrictOnDelete();
            $table->foreignId('work_id')->nullable()->constrained('works')->restrictOnDelete();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        DB::statement("ALTER TABLE warnings ADD CONSTRAINT warnings_severity_check CHECK (severity IN ('info', 'caution', 'critical'))");
        DB::statement('ALTER TABLE warnings ADD CONSTRAINT warnings_single_target_check CHECK (num_nonnulls(hadith_id, narration_id, verse_id, work_id) = 1)');

        Schema::create('warning_translations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('warning_id')->constrained('warnings')->cascadeOnDelete();
            $table->foreignId('locale_id')->constrained('locales')->restrictOnDelete();
            $table->string('title', 255);
            $table->text('body');
            $table->timestamps();

            $table->unique(['warning_id', 'locale_id']);
        });

        // TASK-0703: Private User Reading Preferences
        Schema::create('user_reading_preferences', function (Blueprint $table): void {
            $table->foreignId('user_id')->primary()->constrained('users')->cascadeOnDelete();
            $table->string('default_view_mode', 24)->default('stacked');
            $table->boolean('show_arabic')->default(true);
            $table->boolean('show_transliteration')->default(false);
            $table->boolean('show_warnings')->default(true);
            $table->timestamps();
        });

        Schema::create('user_reading_preference_locales', function (Blueprint $table): void {
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('locale_id')->constrained('locales')->restrictOnDelete();
            $table->unsignedSmallInteger('sort_order')->default(0);

            $table->primary(['user_id', 'locale_id']);
        });

        Schema::create('user_reading_preference_editions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('ref_type', 4);
            $table->unsignedBigInteger('ref_id');
            $table->unsignedSmallInteger('sort_order')->default(0);

            $table->unique(['user_id', 'ref_type', 'ref_id']);
        });

        DB::statement("ALTER TABLE user_reading_preference_editions ADD CONSTRAINT user_reading_pref_editions_type_check CHECK (ref_type IN ('w', 't'))");

        // TASK-0705: Prayer Times & Religious Calendar (Diyanet vs AlAdhan explicit separation)
        Schema::create('prayer_locations', function (Blueprint $table): void {
            $table->id();
            $table->string('country_code', 8);
            $table->string('city_slug', 120);
            $table->string('district_slug', 120)->default('');
            $table->string('name', 160);
            $table->decimal('latitude', 9, 6);
            $table->decimal('longitude', 9, 6);
            $table->string('timezone', 64)->default('Europe/Istanbul');
            $table->string('diyanet_region_id', 32)->nullable();
            $table->timestamps();

            $table->unique(['country_code', 'city_slug', 'district_slug']);
        });

        Schema::create('prayer_methods', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 48)->unique();
            $table->string('provider', 24);
            $table->string('name', 160);
            $table->boolean('is_official')->default(false);
            $table->timestamps();
        });

        DB::statement("ALTER TABLE prayer_methods ADD CONSTRAINT prayer_methods_provider_check CHECK (provider IN ('diyanet', 'aladhan'))");

        Schema::create('prayer_calendars', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('location_id')->constrained('prayer_locations')->cascadeOnDelete();
            $table->foreignId('method_id')->constrained('prayer_methods')->restrictOnDelete();
            $table->date('gregorian_date');
            $table->string('hijri_date', 32)->nullable();
            $table->string('fajr', 8);
            $table->string('sunrise', 8);
            $table->string('dhuhr', 8);
            $table->string('asr', 8);
            $table->string('maghrib', 8);
            $table->string('isha', 8);
            $table->timestampTz('fetched_at')->useCurrent();

            $table->unique(['location_id', 'method_id', 'gregorian_date']);
            $table->index(['location_id', 'method_id', 'gregorian_date']);
        });

        Schema::create('religious_calendar_days', function (Blueprint $table): void {
            $table->id();
            $table->date('gregorian_date');
            $table->string('hijri_date', 32)->nullable();
            $table->string('code', 64);
            $table->foreignId('locale_id')->constrained('locales')->restrictOnDelete();
            $table->string('title', 160);
            $table->text('description')->nullable();
            $table->timestamps();

            $table->unique(['gregorian_date', 'code', 'locale_id']);
        });

        // TASK-0706: Private User Bookmarks
        Schema::create('user_bookmarks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('entity_type', 32);
            $table->unsignedBigInteger('entity_id');
            $table->string('folder', 64)->default('default');
            $table->text('note')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'entity_type', 'entity_id']);
            $table->index(['user_id', 'folder']);
        });

        DB::statement("ALTER TABLE user_bookmarks ADD CONSTRAINT user_bookmarks_entity_type_check CHECK (entity_type IN ('quran_surah', 'quran_verse', 'hadith', 'person', 'work', 'topic'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('user_bookmarks');
        Schema::dropIfExists('religious_calendar_days');
        Schema::dropIfExists('prayer_calendars');
        Schema::dropIfExists('prayer_methods');
        Schema::dropIfExists('prayer_locations');
        Schema::dropIfExists('user_reading_preference_editions');
        Schema::dropIfExists('user_reading_preference_locales');
        Schema::dropIfExists('user_reading_preferences');
        Schema::dropIfExists('warning_translations');
        Schema::dropIfExists('warnings');
        Schema::dropIfExists('commentary_targets');
        Schema::dropIfExists('commentaries');
        Schema::dropIfExists('tafsir_surahs');
        Schema::dropIfExists('tafsir_verses');
        Schema::dropIfExists('tafsir_entries');
    }
};
