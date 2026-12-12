<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('person_names', function (Blueprint $table): void {
            $table->foreign('citation_id')
                ->references('id')
                ->on('source_citations')
                ->restrictOnDelete();
        });

        Schema::table('person_roles', function (Blueprint $table): void {
            $table->foreign('citation_id')
                ->references('id')
                ->on('source_citations')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('person_roles', function (Blueprint $table): void {
            $table->dropForeign(['citation_id']);
        });

        Schema::table('person_names', function (Blueprint $table): void {
            $table->dropForeign(['citation_id']);
        });
    }
};
