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
        Schema::create('read_model_snapshots', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->text('entity_type');
            $table->unsignedBigInteger('entity_id');
            $table->text('locale')->default('global');
            $table->text('projection_kind');
            $table->bigInteger('revision');
            $table->smallInteger('format_version')->default(1);
            $table->text('body_or_uri');
            $table->text('etag');
            $table->text('content_digest');
            $table->integer('byte_length');
            $table->boolean('is_withdrawn')->default(false);
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(
                ['entity_type', 'entity_id', 'locale', 'projection_kind', 'revision', 'format_version'],
                'read_model_snapshots_unique_rev'
            );
        });

        DB::statement('ALTER TABLE read_model_snapshots ADD CONSTRAINT read_model_snapshots_revision_check CHECK (revision > 0)');
        DB::statement('ALTER TABLE read_model_snapshots ADD CONSTRAINT read_model_snapshots_byte_length_check CHECK (byte_length >= 0)');

        Schema::create('read_model_heads', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->text('entity_type');
            $table->unsignedBigInteger('entity_id');
            $table->text('locale')->default('global');
            $table->text('projection_kind');
            $table->bigInteger('published_revision');
            $table->foreignId('snapshot_id')
                ->constrained('read_model_snapshots')
                ->restrictOnDelete();
            $table->text('status');
            $table->timestampTz('published_at');
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(
                ['entity_type', 'entity_id', 'locale', 'projection_kind'],
                'read_model_heads_unique_target'
            );
            $table->index(['status', 'updated_at'], 'read_model_heads_status_idx');
        });

        DB::statement('ALTER TABLE read_model_heads ADD CONSTRAINT read_model_heads_revision_check CHECK (published_revision > 0)');
        DB::statement(
            "ALTER TABLE read_model_heads ADD CONSTRAINT read_model_heads_status_check CHECK (status IN ('published', 'withdrawn', 'tombstone'))"
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('read_model_heads');
        Schema::dropIfExists('read_model_snapshots');
    }
};
