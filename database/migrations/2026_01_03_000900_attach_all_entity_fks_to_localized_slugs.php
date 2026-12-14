<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('localized_slugs')) {
            if (Schema::hasTable('quran_surahs')) {
                DB::statement('ALTER TABLE localized_slugs ADD CONSTRAINT localized_slugs_surah_id_foreign FOREIGN KEY (surah_id) REFERENCES quran_surahs (id) ON DELETE RESTRICT');
            }
            if (Schema::hasTable('hadiths')) {
                DB::statement('ALTER TABLE localized_slugs ADD CONSTRAINT localized_slugs_hadith_id_foreign FOREIGN KEY (hadith_id) REFERENCES hadiths (id) ON DELETE RESTRICT');
            }
            if (Schema::hasTable('topics')) {
                DB::statement('ALTER TABLE localized_slugs ADD CONSTRAINT localized_slugs_topic_id_foreign FOREIGN KEY (topic_id) REFERENCES topics (id) ON DELETE RESTRICT');
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('localized_slugs')) {
            DB::statement('ALTER TABLE localized_slugs DROP CONSTRAINT IF EXISTS localized_slugs_topic_id_foreign');
            DB::statement('ALTER TABLE localized_slugs DROP CONSTRAINT IF EXISTS localized_slugs_hadith_id_foreign');
            DB::statement('ALTER TABLE localized_slugs DROP CONSTRAINT IF EXISTS localized_slugs_surah_id_foreign');
        }
    }
};
