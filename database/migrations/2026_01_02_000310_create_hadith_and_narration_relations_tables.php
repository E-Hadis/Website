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
        Schema::create('hadith_relations', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('from_hadith_id')
                ->constrained('hadiths')
                ->restrictOnDelete();
            $table->foreignId('to_hadith_id')
                ->constrained('hadiths')
                ->restrictOnDelete();
            $table->string('relation_type', 48);
            $table->text('evidence')->nullable();
            $table->foreignId('scholar_id')
                ->nullable()
                ->constrained('persons')
                ->restrictOnDelete();
            $table->foreignId('citation_id')
                ->nullable()
                ->constrained('source_citations')
                ->restrictOnDelete();
            $table->foreignId('raw_record_id')
                ->nullable()
                ->constrained('raw_records')
                ->restrictOnDelete();
            $table->string('review_state', 24)->default('candidate');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['from_hadith_id', 'to_hadith_id', 'relation_type']);
            $table->index(['to_hadith_id', 'relation_type']);
        });

        DB::statement('ALTER TABLE hadith_relations ADD CONSTRAINT hadith_relations_no_self_link_check CHECK (from_hadith_id <> to_hadith_id)');
        DB::statement("ALTER TABLE hadith_relations ADD CONSTRAINT hadith_relations_type_check CHECK (relation_type IN ('same_meaning', 'different_wording', 'abridged', 'expanded', 'explanatory_variant', 'candidate_duplicate'))");
        DB::statement("ALTER TABLE hadith_relations ADD CONSTRAINT hadith_relations_review_state_check CHECK (review_state IN ('verified', 'candidate', 'draft', 'rejected'))");

        Schema::create('narration_relations', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('from_narration_id')
                ->constrained('hadith_narrations')
                ->restrictOnDelete();
            $table->foreignId('to_narration_id')
                ->constrained('hadith_narrations')
                ->restrictOnDelete();
            $table->string('relation_type', 48);
            $table->text('evidence')->nullable();
            $table->foreignId('scholar_id')
                ->nullable()
                ->constrained('persons')
                ->restrictOnDelete();
            $table->foreignId('citation_id')
                ->nullable()
                ->constrained('source_citations')
                ->restrictOnDelete();
            $table->foreignId('raw_record_id')
                ->nullable()
                ->constrained('raw_records')
                ->restrictOnDelete();
            $table->string('review_state', 24)->default('candidate');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['from_narration_id', 'to_narration_id', 'relation_type']);
            $table->index(['to_narration_id', 'relation_type']);
        });

        DB::statement('ALTER TABLE narration_relations ADD CONSTRAINT narration_relations_no_self_link_check CHECK (from_narration_id <> to_narration_id)');
        DB::statement("ALTER TABLE narration_relations ADD CONSTRAINT narration_relations_type_check CHECK (relation_type IN ('mutabi', 'shahid', 'taraf_candidate', 'meaning_group_candidate', 'source_variant'))");
        DB::statement("ALTER TABLE narration_relations ADD CONSTRAINT narration_relations_review_state_check CHECK (review_state IN ('verified', 'candidate', 'draft', 'rejected'))");

        OutboxTriggerInstaller::install('hadith_relations', 'hadith', 'from_hadith_id');
        OutboxTriggerInstaller::install('narration_relations', 'narration', 'from_narration_id');
    }

    public function down(): void
    {
        foreach (['narration_relations', 'hadith_relations'] as $t) {
            if (Schema::hasTable($t)) {
                OutboxTriggerInstaller::uninstall($t);
            }
        }

        Schema::dropIfExists('narration_relations');
        Schema::dropIfExists('hadith_relations');
    }
};
