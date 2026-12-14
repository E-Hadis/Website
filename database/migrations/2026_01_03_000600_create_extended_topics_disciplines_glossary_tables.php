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
        Schema::create('verse_topics', function (Blueprint $table): void {
            $table->foreignId('verse_id')
                ->constrained('quran_verses')
                ->restrictOnDelete();
            $table->foreignId('topic_id')
                ->constrained('topics')
                ->restrictOnDelete();
            $table->string('review_state', 32)->default('verified');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->primary(['verse_id', 'topic_id']);
            $table->index(['topic_id', 'verse_id'], 'verse_topics_topic_verse_idx');
        });

        Schema::create('surah_topics', function (Blueprint $table): void {
            $table->foreignId('surah_id')
                ->constrained('quran_surahs')
                ->restrictOnDelete();
            $table->foreignId('topic_id')
                ->constrained('topics')
                ->restrictOnDelete();
            $table->string('review_state', 32)->default('verified');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->primary(['surah_id', 'topic_id']);
            $table->index(['topic_id', 'surah_id'], 'surah_topics_topic_surah_idx');
        });

        Schema::create('work_topics', function (Blueprint $table): void {
            $table->foreignId('work_id')
                ->constrained('works')
                ->restrictOnDelete();
            $table->foreignId('topic_id')
                ->constrained('topics')
                ->restrictOnDelete();
            $table->string('review_state', 32)->default('verified');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->primary(['work_id', 'topic_id']);
            $table->index(['topic_id', 'work_id'], 'work_topics_topic_work_idx');
        });

        // Extend topic_assignment_evidence (TASK-0208) with verse/surah/work composite FKs and 4-column num_nonnulls=1.
        Schema::table('topic_assignment_evidence', function (Blueprint $table): void {
            $table->unsignedBigInteger('verse_id')->nullable()->after('hadith_id');
            $table->unsignedBigInteger('surah_id')->nullable()->after('verse_id');
            $table->unsignedBigInteger('work_id')->nullable()->after('surah_id');
        });

        DB::statement('ALTER TABLE topic_assignment_evidence DROP CONSTRAINT topic_assignment_evidence_target_check');
        DB::statement('ALTER TABLE topic_assignment_evidence ADD CONSTRAINT topic_assignment_evidence_target_check CHECK (num_nonnulls(hadith_id, verse_id, surah_id, work_id) = 1)');
        DB::statement('ALTER TABLE topic_assignment_evidence ADD CONSTRAINT topic_assignment_evidence_verse_topic_fk FOREIGN KEY (verse_id, topic_id) REFERENCES verse_topics (verse_id, topic_id) ON DELETE RESTRICT');
        DB::statement('ALTER TABLE topic_assignment_evidence ADD CONSTRAINT topic_assignment_evidence_surah_topic_fk FOREIGN KEY (surah_id, topic_id) REFERENCES surah_topics (surah_id, topic_id) ON DELETE RESTRICT');
        DB::statement('ALTER TABLE topic_assignment_evidence ADD CONSTRAINT topic_assignment_evidence_work_topic_fk FOREIGN KEY (work_id, topic_id) REFERENCES work_topics (work_id, topic_id) ON DELETE RESTRICT');

        Schema::create('disciplines', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->uuid('public_id')->unique();
            $table->string('code', 64)->unique();
            $table->foreignId('parent_id')
                ->nullable()
                ->constrained('disciplines')
                ->restrictOnDelete();
            $table->string('state', 24)->default('active');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
        });

        DB::statement('ALTER TABLE disciplines ADD CONSTRAINT disciplines_no_self_parent_check CHECK (parent_id IS NULL OR parent_id <> id)');

        Schema::create('discipline_translations', function (Blueprint $table): void {
            $table->foreignId('discipline_id')
                ->constrained('disciplines')
                ->restrictOnDelete();
            $table->foreignId('locale_id')
                ->constrained('locales')
                ->restrictOnDelete();
            $table->text('name');
            $table->text('description')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->primary(['discipline_id', 'locale_id']);
        });

        Schema::create('work_disciplines', function (Blueprint $table): void {
            $table->foreignId('work_id')
                ->constrained('works')
                ->restrictOnDelete();
            $table->foreignId('discipline_id')
                ->constrained('disciplines')
                ->restrictOnDelete();
            $table->foreignId('citation_id')
                ->nullable()
                ->constrained('source_citations')
                ->restrictOnDelete();
            $table->string('review_state', 32)->default('verified');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->primary(['work_id', 'discipline_id']);
        });

        Schema::create('glossary_terms', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->uuid('public_id')->unique();
            $table->string('code', 64)->unique();
            $table->text('original_term');
            $table->foreignId('citation_id')
                ->nullable()
                ->constrained('source_citations')
                ->restrictOnDelete();
            $table->string('review_state', 32)->default('verified');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
        });

        Schema::create('glossary_translations', function (Blueprint $table): void {
            $table->foreignId('term_id')
                ->constrained('glossary_terms')
                ->restrictOnDelete();
            $table->foreignId('locale_id')
                ->constrained('locales')
                ->restrictOnDelete();
            $table->text('label');
            $table->text('definition');
            $table->foreignId('citation_id')
                ->nullable()
                ->constrained('source_citations')
                ->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->primary(['term_id', 'locale_id']);
        });

        OutboxTriggerInstaller::install('verse_topics', 'topic', 'topic_id');
        OutboxTriggerInstaller::install('surah_topics', 'topic', 'topic_id');
        OutboxTriggerInstaller::install('work_topics', 'topic', 'topic_id');
        OutboxTriggerInstaller::install('glossary_terms', 'glossary', 'id');
        OutboxTriggerInstaller::install('glossary_translations', 'glossary', 'locale_id');
    }

    public function down(): void
    {
        foreach (['glossary_translations', 'glossary_terms', 'work_topics', 'surah_topics', 'verse_topics'] as $t) {
            if (Schema::hasTable($t)) {
                OutboxTriggerInstaller::uninstall($t);
            }
        }

        if (Schema::hasColumn('topic_assignment_evidence', 'verse_id')) {
            DB::statement('ALTER TABLE topic_assignment_evidence DROP CONSTRAINT IF EXISTS topic_assignment_evidence_verse_topic_fk');
            DB::statement('ALTER TABLE topic_assignment_evidence DROP CONSTRAINT IF EXISTS topic_assignment_evidence_surah_topic_fk');
            DB::statement('ALTER TABLE topic_assignment_evidence DROP CONSTRAINT IF EXISTS topic_assignment_evidence_work_topic_fk');
            DB::statement('ALTER TABLE topic_assignment_evidence DROP CONSTRAINT IF EXISTS topic_assignment_evidence_target_check');
            Schema::table('topic_assignment_evidence', function (Blueprint $table): void {
                $table->dropColumn(['verse_id', 'surah_id', 'work_id']);
            });
            DB::statement('ALTER TABLE topic_assignment_evidence ADD CONSTRAINT topic_assignment_evidence_target_check CHECK (hadith_id IS NOT NULL)');
        }

        Schema::dropIfExists('glossary_translations');
        Schema::dropIfExists('glossary_terms');
        Schema::dropIfExists('work_disciplines');
        Schema::dropIfExists('discipline_translations');
        Schema::dropIfExists('disciplines');
        Schema::dropIfExists('work_topics');
        Schema::dropIfExists('surah_topics');
        Schema::dropIfExists('verse_topics');
    }
};
