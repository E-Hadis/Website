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
        Schema::create('locales', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->string('code', 32)->unique();
            $table->text('name');
            $table->text('native_name')->nullable();
            $table->string('direction', 3);
            $table->boolean('enabled')->default(true);
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
        });

        DB::statement("ALTER TABLE locales ADD CONSTRAINT locales_direction_check CHECK (direction IN ('ltr', 'rtl'))");

        Schema::create('licenses', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->string('code', 64)->unique();
            $table->text('name');
            $table->text('url')->nullable();
            $table->boolean('attribution_required')->default(true);
            $table->text('attribution_text')->nullable();
            $table->text('terms_summary')->nullable();
            $table->boolean('commercial_allowed')->nullable();
            $table->boolean('derivatives_allowed')->nullable();
            $table->timestampTz('reviewed_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('licenses');
        Schema::dropIfExists('locales');
    }
};
