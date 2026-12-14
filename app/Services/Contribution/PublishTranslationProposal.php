<?php

declare(strict_types=1);

namespace App\Services\Contribution;

use App\Services\Translation\TranslationService;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Atomic FOR UPDATE publication & revoke engine (TASK-0604).
 * Guarantees:
 * - Strict recount of human_approve_count for exact candidate_hash (>= policy.min_human_votes, default 20)
 * - Independent AI verdict MUST be 'pass' for exact candidate_hash
 * - Stale base_publication_version -> 409 Conflict
 * - High-risk proposals require scholar_reviewer_id before publication
 * - Exactly-once under concurrent workers via PostgreSQL FOR UPDATE locks
 * - Safe revoke/rollback to previous_revision_id
 */
final class PublishTranslationProposal
{
    public function __construct(
        private readonly TranslationService $translationService,
    ) {}

    /**
     * @return array{published: bool, status: string, revision_id: int|null, reason: string}
     */
    public function execute(int $proposalId, ?int $scholarReviewerId = null): array
    {
        $conn = DB::connection('pgsql_direct');

        return $conn->transaction(function () use ($conn, $proposalId, $scholarReviewerId): array {
            $proposal = $conn->table('translation_proposals')
                ->where('id', $proposalId)
                ->lockForUpdate()
                ->first();

            if ($proposal === null) {
                throw new RuntimeException('Proposal not found.', 404);
            }

            // Exactly-once idempotency guard for concurrent publish workers
            if ((string) $proposal->status === 'published') {
                return [
                    'published' => true,
                    'status' => 'published',
                    'revision_id' => $proposal->published_revision_id !== null ? (int) $proposal->published_revision_id : null,
                    'reason' => 'already_published',
                ];
            }

            if (in_array((string) $proposal->status, ['rejected', 'revoked'], true)) {
                return [
                    'published' => false,
                    'status' => (string) $proposal->status,
                    'revision_id' => null,
                    'reason' => 'proposal_closed',
                ];
            }

            // Lock the target row to prevent concurrent publications to the same translation_target
            $targetId = (int) $proposal->target_id;
            $conn->table('translation_targets')->where('id', $targetId)->lockForUpdate()->first();

            $currentVersion = (int) ($conn->table('translation_publications')
                ->where('target_id', $targetId)
                ->value('publication_version') ?? 0);

            if ((int) $proposal->base_publication_version !== $currentVersion) {
                throw new RuntimeException('Stale base_publication_version: target was updated since proposal creation.', 409);
            }

            $policy = $conn->table('contribution_policies')->where('id', (int) $proposal->policy_id)->first();
            $minVotes = $policy !== null ? (int) $policy->min_human_votes : 20;
            $requireAi = $policy !== null ? (bool) $policy->require_ai_pass : true;
            $requireScholar = $policy !== null ? (bool) $policy->require_scholar_for_high_risk : true;

            $hash = (string) $proposal->candidate_hash;

            // Recount distinct eligible human approvals for the EXACT candidate_hash
            $approveCount = $conn->table('translation_votes')
                ->where('proposal_id', $proposalId)
                ->where('candidate_hash', $hash)
                ->where('vote', 'approve')
                ->count();

            if ($approveCount < $minVotes) {
                return [
                    'published' => false,
                    'status' => (string) $proposal->status,
                    'revision_id' => null,
                    'reason' => "insufficient_human_votes:{$approveCount}/{$minVotes}",
                ];
            }

            if ($requireAi) {
                $latestAi = $conn->table('translation_ai_reviews')
                    ->where('proposal_id', $proposalId)
                    ->where('candidate_hash', $hash)
                    ->where('review_type', 'independent_review')
                    ->orderByDesc('id')
                    ->first();

                if ($latestAi === null || (string) $latestAi->verdict !== 'pass') {
                    return [
                        'published' => false,
                        'status' => (string) $proposal->status,
                        'revision_id' => null,
                        'reason' => 'ai_review_not_passed:'.($latestAi !== null ? (string) $latestAi->verdict : 'missing'),
                    ];
                }
            }

            $effectiveScholarId = $scholarReviewerId ?? ($proposal->scholar_reviewer_id !== null ? (int) $proposal->scholar_reviewer_id : null);
            if ((string) $proposal->risk_tier === 'high_risk' && $requireScholar && $effectiveScholarId === null) {
                $conn->table('translation_proposals')->where('id', $proposalId)->update([
                    'status' => 'awaiting_scholar',
                    'updated_at' => now(),
                ]);

                return [
                    'published' => false,
                    'status' => 'awaiting_scholar',
                    'revision_id' => null,
                    'reason' => 'scholar_review_required',
                ];
            }

            $previousPub = $conn->table('translation_publications')
                ->where('target_id', $targetId)
                ->first(['current_revision_id']);
            $previousRevId = $previousPub !== null ? (int) $previousPub->current_revision_id : null;

            // Publish immutable revision & update publication pointer via TranslationService
            $rev = $this->translationService->publishCommunityRevision(
                targetId: $targetId,
                text: (string) $proposal->proposed_text,
                authorUserId: (int) $proposal->author_user_id,
                origin: 'human',
            );

            $conn->table('translation_proposals')->where('id', $proposalId)->update([
                'status' => 'published',
                'scholar_reviewer_id' => $effectiveScholarId,
                'published_revision_id' => $rev['revision_id'],
                'previous_revision_id' => $previousRevId,
                'updated_at' => now(),
            ]);

            $conn->table('translation_review_events')->insert([
                'proposal_id' => $proposalId,
                'actor_user_id' => $effectiveScholarId ?? (int) $proposal->author_user_id,
                'event_type' => 'proposal_published',
                'payload_json' => json_encode([
                    'revision_id' => $rev['revision_id'],
                    'previous_revision_id' => $previousRevId,
                    'approve_count' => $approveCount,
                ], JSON_THROW_ON_ERROR),
                'created_at' => now(),
            ]);

            return [
                'published' => true,
                'status' => 'published',
                'revision_id' => $rev['revision_id'],
                'reason' => 'published',
            ];
        });
    }

    /**
     * Revoke a published proposal and rollback translation_publications to previous_revision_id.
     */
    public function revoke(int $proposalId, int $moderatorUserId, string $reason): bool
    {
        $conn = DB::connection('pgsql_direct');

        return $conn->transaction(static function () use ($conn, $proposalId, $moderatorUserId, $reason): bool {
            $proposal = $conn->table('translation_proposals')->where('id', $proposalId)->lockForUpdate()->first();
            if ($proposal === null || (string) $proposal->status !== 'published') {
                return false;
            }

            $targetId = (int) $proposal->target_id;
            $prevRevId = $proposal->previous_revision_id !== null ? (int) $proposal->previous_revision_id : null;

            if ($prevRevId !== null) {
                $conn->table('translation_publications')
                    ->where('target_id', $targetId)
                    ->update([
                        'current_revision_id' => $prevRevId,
                        'updated_at' => now(),
                    ]);
            } else {
                $conn->table('translation_publications')->where('target_id', $targetId)->delete();
            }

            $conn->table('translation_proposals')->where('id', $proposalId)->update([
                'status' => 'revoked',
                'updated_at' => now(),
            ]);

            $conn->table('translation_review_events')->insert([
                'proposal_id' => $proposalId,
                'actor_user_id' => $moderatorUserId,
                'event_type' => 'proposal_revoked_and_rolled_back',
                'payload_json' => json_encode([
                    'reason' => $reason,
                    'rolled_back_to_revision_id' => $prevRevId,
                ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'created_at' => now(),
            ]);

            return true;
        });
    }
}
