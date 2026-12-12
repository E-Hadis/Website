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
        Schema::create('users', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->uuid('public_id')->unique();
            $table->string('name', 120);
            $table->string('email', 255)->unique();
            $table->timestampTz('email_verified_at')->nullable();
            $table->text('password');
            $table->foreignId('preferred_locale_id')
                ->nullable()
                ->constrained('locales')
                ->restrictOnDelete();
            $table->string('status', 24)->default('active');
            $table->rememberToken();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
        });

        DB::statement(
            "ALTER TABLE users ADD CONSTRAINT users_status_check CHECK (status IN ('active', 'suspended', 'anonymized'))"
        );

        Schema::create('roles', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->string('code', 48)->unique();
            $table->text('description')->nullable();
            $table->timestampTz('created_at')->useCurrent();
        });

        Schema::create('user_roles', function (Blueprint $table): void {
            $table->bigIncrements('id')->generatedAs()->always();
            $table->foreignId('user_id')
                ->constrained('users')
                ->restrictOnDelete();
            $table->foreignId('role_id')
                ->constrained('roles')
                ->restrictOnDelete();
            $table->string('scope_type', 32)->nullable();
            $table->unsignedBigInteger('scope_id')->nullable();
            $table->foreignId('granted_by_user_id')
                ->nullable()
                ->constrained('users')
                ->restrictOnDelete();
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->index(['user_id', 'revoked_at']);
            $table->index('role_id');
        });

        DB::statement(
            'ALTER TABLE user_roles ADD CONSTRAINT user_roles_scope_pair_check CHECK ((scope_type IS NULL AND scope_id IS NULL) OR (scope_type IS NOT NULL AND scope_id IS NOT NULL))'
        );
        DB::statement(
            'CREATE UNIQUE INDEX user_roles_global_unique_idx ON user_roles (user_id, role_id) WHERE revoked_at IS NULL AND scope_type IS NULL'
        );
        DB::statement(
            'CREATE UNIQUE INDEX user_roles_scoped_unique_idx ON user_roles (user_id, role_id, scope_type, scope_id) WHERE revoked_at IS NULL AND scope_type IS NOT NULL'
        );

        Schema::create('admin_mfa_secrets', function (Blueprint $table): void {
            $table->foreignId('user_id')
                ->primary()
                ->constrained('users')
                ->restrictOnDelete();
            $table->text('totp_secret_encrypted');
            $table->jsonb('recovery_codes_hash');
            $table->timestampTz('confirmed_at')->nullable();
            $table->timestampTz('last_used_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_mfa_secrets');
        Schema::dropIfExists('user_roles');
        Schema::dropIfExists('roles');
        Schema::dropIfExists('users');
    }
};
