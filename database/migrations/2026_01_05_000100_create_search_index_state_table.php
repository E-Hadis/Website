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
        Schema::create('search_index_state', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->string('index_family', 48);
            $table->string('locale_code', 32);
            $table->integer('generation');
            $table->string('collection_name', 128)->unique();
            $table->string('alias_name', 128);
            $table->bigInteger('outbox_watermark')->default(0);
            $table->string('status', 24)->default('building');
            $table->bigInteger('doc_count')->default(0);
            $table->timestampTz('activated_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->index(['index_family', 'locale_code', 'generation']);
        });

        DB::statement("ALTER TABLE search_index_state ADD CONSTRAINT search_index_state_family_check CHECK (index_family IN ('library_search', 'narration_search', 'docs_search'))");
        DB::statement('ALTER TABLE search_index_state ADD CONSTRAINT search_index_state_gen_check CHECK (generation >= 1)');
        DB::statement("ALTER TABLE search_index_state ADD CONSTRAINT search_index_state_status_check CHECK (status IN ('building', 'active', 'standby', 'retired'))");
        DB::statement("CREATE UNIQUE INDEX search_index_state_active_unique ON search_index_state (index_family, locale_code) WHERE status = 'active'");
    }

    public function down(): void
    {
        Schema::dropIfExists('search_index_state');
    }
};
