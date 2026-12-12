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
        // Extend row ref extractor so localized_slugs/route_segments old & new FK references stay visible to outbox builders.
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION ehadis_extract_row_refs(row_data JSONB)
RETURNS JSONB AS $$
BEGIN
    RETURN jsonb_strip_nulls(jsonb_build_object(
        'id', row_data -> 'id',
        'code', row_data -> 'code',
        'key', row_data -> 'key',
        'locale_id', row_data -> 'locale_id',
        'primary_language_id', row_data -> 'primary_language_id',
        'person_id', row_data -> 'person_id',
        'work_id', row_data -> 'work_id',
        'edition_id', row_data -> 'edition_id',
        'surah_id', row_data -> 'surah_id',
        'hadith_id', row_data -> 'hadith_id',
        'topic_id', row_data -> 'topic_id',
        'commentary_id', row_data -> 'commentary_id',
        'entity_type', row_data -> 'entity_type',
        'normalized_slug', row_data -> 'normalized_slug',
        'data_source_id', row_data -> 'data_source_id',
        'license_id', row_data -> 'license_id',
        'target_type', row_data -> 'target_type',
        'target_id', row_data -> 'target_id',
        'enabled', row_data -> 'enabled',
        'trust_status', row_data -> 'trust_status',
        'rights_state', row_data -> 'rights_state',
        'identity_state', row_data -> 'identity_state',
        'publication_state', row_data -> 'publication_state',
        'state', row_data -> 'state',
        'review_state', row_data -> 'review_state'
    ));
END;
$$ LANGUAGE plpgsql IMMUTABLE;
SQL);

        Schema::create('localized_slugs', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('locale_id')
                ->constrained('locales')
                ->restrictOnDelete();
            $table->text('entity_type');
            $table->unsignedBigInteger('surah_id')->nullable();
            $table->unsignedBigInteger('hadith_id')->nullable();
            $table->unsignedBigInteger('topic_id')->nullable();
            $table->foreignId('person_id')
                ->nullable()
                ->constrained('persons')
                ->restrictOnDelete();
            $table->foreignId('work_id')
                ->nullable()
                ->constrained('works')
                ->restrictOnDelete();
            $table->unsignedBigInteger('commentary_id')->nullable();
            $table->text('slug');
            $table->text('normalized_slug');
            $table->boolean('is_current')->default(true);
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('retired_at')->nullable();

            $table->unique(['locale_id', 'entity_type', 'normalized_slug'], 'localized_slugs_unique_alias');
            $table->index(['entity_type', 'locale_id', 'is_current'], 'localized_slugs_lookup_idx');
        });

        DB::statement(
            "ALTER TABLE localized_slugs ADD CONSTRAINT localized_slugs_entity_type_check CHECK (entity_type IN ('surah', 'hadith', 'topic', 'person', 'work', 'commentary'))"
        );
        DB::statement(
            'ALTER TABLE localized_slugs ADD CONSTRAINT localized_slugs_single_target_check CHECK (num_nonnulls(surah_id, hadith_id, topic_id, person_id, work_id, commentary_id) = 1)'
        );
        DB::statement(<<<'SQL'
ALTER TABLE localized_slugs ADD CONSTRAINT localized_slugs_type_matches_fk_check CHECK (
    (entity_type = 'surah' AND surah_id IS NOT NULL)
    OR (entity_type = 'hadith' AND hadith_id IS NOT NULL)
    OR (entity_type = 'topic' AND topic_id IS NOT NULL)
    OR (entity_type = 'person' AND person_id IS NOT NULL)
    OR (entity_type = 'work' AND work_id IS NOT NULL)
    OR (entity_type = 'commentary' AND commentary_id IS NOT NULL)
)
SQL);
        DB::statement(
            'ALTER TABLE localized_slugs ADD CONSTRAINT localized_slugs_current_retired_check CHECK ((is_current = true AND retired_at IS NULL) OR (is_current = false AND retired_at IS NOT NULL))'
        );

        DB::statement('CREATE UNIQUE INDEX localized_slugs_current_surah_idx ON localized_slugs (locale_id, surah_id) WHERE is_current AND surah_id IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX localized_slugs_current_hadith_idx ON localized_slugs (locale_id, hadith_id) WHERE is_current AND hadith_id IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX localized_slugs_current_topic_idx ON localized_slugs (locale_id, topic_id) WHERE is_current AND topic_id IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX localized_slugs_current_person_idx ON localized_slugs (locale_id, person_id) WHERE is_current AND person_id IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX localized_slugs_current_work_idx ON localized_slugs (locale_id, work_id) WHERE is_current AND work_id IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX localized_slugs_current_commentary_idx ON localized_slugs (locale_id, commentary_id) WHERE is_current AND commentary_id IS NOT NULL');

        Schema::create('localized_route_segments', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('locale_id')
                ->constrained('locales')
                ->restrictOnDelete();
            $table->text('entity_type');
            $table->text('segment');
            $table->text('normalized_segment');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['locale_id', 'entity_type'], 'localized_route_segments_locale_type_unique');
            $table->unique(['locale_id', 'normalized_segment'], 'localized_route_segments_locale_segment_unique');
        });

        OutboxTriggerInstaller::install('localized_slugs', 'localized_slug', 'id');
        OutboxTriggerInstaller::install('localized_route_segments', 'route_segment', 'id');
    }

    public function down(): void
    {
        OutboxTriggerInstaller::uninstall('localized_route_segments');
        OutboxTriggerInstaller::uninstall('localized_slugs');

        Schema::dropIfExists('localized_route_segments');
        Schema::dropIfExists('localized_slugs');
    }
};
