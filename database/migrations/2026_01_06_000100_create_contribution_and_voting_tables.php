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
        Schema::create('contribution_policies', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('version')->unique();
            $table->unsignedInteger('min_human_votes')->default(20);
            $table->boolean('require_ai_pass')->default(true);
            $table->boolean('require_scholar_for_high_risk')->default(true);
            $table->unsignedInteger('min_account_age_days')->default(7);
            $table->unsignedInteger('daily_proposal_limit')->default(10);
            $table->unsignedInteger('daily_vote_limit')->default(50);
            $table->boolean('is_active')->default(false);
            $table->timestamps();
        });

        DB::statement('CREATE UNIQUE INDEX contribution_policies_single_active_idx ON contribution_policies (is_active) WHERE is_active = true');

        Schema::create('contributor_profiles', function (Blueprint $table): void {
            $table->foreignId('user_id')->primary()->constrained('users')->cascadeOnDelete();
            $table->integer('trust_score')->default(0);
            $table->unsignedInteger('accepted_count')->default(0);
            $table->unsignedInteger('rejected_count')->default(0);
            $table->boolean('is_suspended')->default(false);
            $table->timestampTz('suspended_until')->nullable();
            $table->timestamps();
        });

        Schema::create('contributor_language_checks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('locale_id')->constrained('locales')->restrictOnDelete();
            $table->string('status', 24)->default('pending');
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('verified_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'locale_id']);
        });

        Schema::create('translation_proposals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('target_id')->constrained('translation_targets')->restrictOnDelete();
            $table->foreignId('author_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('policy_id')->constrained('contribution_policies')->restrictOnDelete();
            $table->unsignedInteger('base_publication_version')->default(0);
            $table->text('proposed_text');
            $table->string('candidate_hash', 64);
            $table->string('risk_tier', 24)->default('standard');
            $table->string('status', 32)->default('voting');
            $table->unsignedInteger('human_approve_count')->default(0);
            $table->unsignedInteger('human_reject_count')->default(0);
            $table->string('ai_verdict', 24)->nullable();
            $table->foreignId('scholar_reviewer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('published_revision_id')->nullable()->constrained('translation_revisions')->nullOnDelete();
            $table->foreignId('previous_revision_id')->nullable()->constrained('translation_revisions')->nullOnDelete();
            $table->timestamps();

            $table->index(['target_id', 'status']);
            $table->index(['author_user_id', 'created_at']);
        });

        DB::statement("ALTER TABLE translation_proposals ADD CONSTRAINT translation_proposals_risk_check CHECK (risk_tier IN ('standard', 'high_risk'))");
        DB::statement("ALTER TABLE translation_proposals ADD CONSTRAINT translation_proposals_status_check CHECK (status IN ('pending', 'ai_reviewing', 'voting', 'awaiting_scholar', 'published', 'rejected', 'revoked'))");

        Schema::create('translation_votes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('proposal_id')->constrained('translation_proposals')->cascadeOnDelete();
            $table->foreignId('voter_user_id')->constrained('users')->restrictOnDelete();
            $table->string('candidate_hash', 64);
            $table->string('vote', 16);
            $table->text('reason')->nullable();
            $table->string('voter_ip_hash', 64)->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['proposal_id', 'voter_user_id', 'candidate_hash'], 'translation_votes_unique_per_candidate');
            $table->index(['proposal_id', 'candidate_hash', 'vote']);
        });

        DB::statement("ALTER TABLE translation_votes ADD CONSTRAINT translation_votes_vote_check CHECK (vote IN ('approve', 'reject'))");

        Schema::create('translation_ai_reviews', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('proposal_id')->constrained('translation_proposals')->cascadeOnDelete();
            $table->string('candidate_hash', 64);
            $table->string('vendor', 48);
            $table->string('model', 96);
            $table->string('review_type', 32)->default('independent_review');
            $table->string('verdict', 24);
            $table->decimal('confidence_score', 5, 4)->nullable();
            $table->jsonb('findings_json')->nullable();
            $table->unsignedInteger('prompt_tokens')->default(0);
            $table->unsignedInteger('completion_tokens')->default(0);
            $table->unsignedBigInteger('cost_micros')->default(0);
            $table->timestampTz('created_at')->useCurrent();

            $table->index(['proposal_id', 'candidate_hash', 'review_type']);
        });

        DB::statement("ALTER TABLE translation_ai_reviews ADD CONSTRAINT translation_ai_reviews_verdict_check CHECK (verdict IN ('pass', 'fail', 'timeout', 'error'))");

        Schema::create('translation_review_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('proposal_id')->constrained('translation_proposals')->cascadeOnDelete();
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('event_type', 48);
            $table->jsonb('payload_json')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->index(['proposal_id', 'created_at']);
        });

        Schema::create('translation_reports', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('proposal_id')->constrained('translation_proposals')->cascadeOnDelete();
            $table->foreignId('reporter_user_id')->constrained('users')->restrictOnDelete();
            $table->string('reason_code', 48);
            $table->text('details')->nullable();
            $table->string('status', 24)->default('open');
            $table->timestamps();
        });

        Schema::create('contribution_moderation', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('moderator_user_id')->constrained('users')->restrictOnDelete();
            $table->string('action', 32);
            $table->text('reason');
            $table->timestampTz('expires_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
        });

        Schema::create('translation_jobs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('proposal_id')->constrained('translation_proposals')->cascadeOnDelete();
            $table->string('job_type', 32);
            $table->string('status', 24)->default('queued');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->unsignedBigInteger('cost_budget_micros')->default(50000);
            $table->unsignedBigInteger('cost_spent_micros')->default(0);
            $table->text('error_message')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('translation_jobs');
        Schema::dropIfExists('contribution_moderation');
        Schema::dropIfExists('translation_reports');
        Schema::dropIfExists('translation_review_events');
        Schema::dropIfExists('translation_ai_reviews');
        Schema::dropIfExists('translation_votes');
        Schema::dropIfExists('translation_proposals');
        Schema::dropIfExists('contributor_language_checks');
        Schema::dropIfExists('contributor_profiles');
        Schema::dropIfExists('contribution_policies');
    }
};
