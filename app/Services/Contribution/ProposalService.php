<?php

declare(strict_types=1);

namespace App\Services\Contribution;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * Handles translation proposal submission, candidate_hash invalidation on edit,
 * and anti-Sybil human voting (no self-vote, no duplicate vote per candidate_hash — TASK-0602).
 */
final class ProposalService
{
    public function __construct(
        private readonly ContributionPolicyService $policyService,
    ) {}

    public static function hashCandidateText(string $text): string
    {
        return hash('sha256', trim($text));
    }

    /**
     * @return array{id: int, candidate_hash: string, base_publication_version: int, status: string}
     */
    public function submit(
        int $targetId,
        int $authorUserId,
        string $proposedText,
        string $riskTier = 'standard',
        ?int $expectedBaseVersion = null,
    ): array {
        $trimmed = trim($proposedText);
        if ($trimmed === '') {
            throw new InvalidArgumentException('Proposed translation text cannot be empty.');
        }

        if (! in_array($riskTier, ['standard', 'high_risk'], true)) {
            throw new InvalidArgumentException("Invalid risk tier [{$riskTier}].");
        }

        $conn = DB::connection('pgsql_direct');
        $this->assertUserNotSuspended($authorUserId);

        $policy = $this->policyService->activePolicy();
        $currentVersion = $this->currentPublicationVersion($targetId);

        if ($expectedBaseVersion !== null && $expectedBaseVersion !== $currentVersion) {
            throw new RuntimeException('Stale base_publication_version.', 409);
        }

        $hash = self::hashCandidateText($trimmed);

        $proposalId = (int) $conn->transaction(static function () use ($conn, $targetId, $authorUserId, $policy, $currentVersion, $trimmed, $hash, $riskTier): int {
            $id = (int) $conn->table('translation_proposals')->insertGetId([
                'target_id' => $targetId,
                'author_user_id' => $authorUserId,
                'policy_id' => (int) $policy->id,
                'base_publication_version' => $currentVersion,
                'proposed_text' => $trimmed,
                'candidate_hash' => $hash,
                'risk_tier' => $riskTier,
                'status' => 'voting',
                'human_approve_count' => 0,
                'human_reject_count' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $conn->table('translation_review_events')->insert([
                'proposal_id' => $id,
                'actor_user_id' => $authorUserId,
                'event_type' => 'proposal_submitted',
                'payload_json' => json_encode(['candidate_hash' => $hash, 'risk_tier' => $riskTier], JSON_THROW_ON_ERROR),
                'created_at' => now(),
            ]);

            return $id;
        });

        return [
            'id' => $proposalId,
            'candidate_hash' => $hash,
            'base_publication_version' => $currentVersion,
            'status' => 'voting',
        ];
    }

    /**
     * Updating proposal text changes candidate_hash and resets prior human votes & AI verdict (§5.2).
     */
    public function updateText(int $proposalId, int $authorUserId, string $newText): string
    {
        $trimmed = trim($newText);
        if ($trimmed === '') {
            throw new InvalidArgumentException('Proposed translation text cannot be empty.');
        }

        $conn = DB::connection('pgsql_direct');
        $proposal = $conn->table('translation_proposals')->where('id', $proposalId)->first();
        if ($proposal === null) {
            throw new RuntimeException('Proposal not found.', 404);
        }
        if ((int) $proposal->author_user_id !== $authorUserId) {
            throw new RuntimeException('Only the author can edit this proposal.', 403);
        }
        if (in_array((string) $proposal->status, ['published', 'revoked'], true)) {
            throw new RuntimeException('Cannot edit a finalized proposal.', 409);
        }

        $newHash = self::hashCandidateText($trimmed);
        if ($newHash === (string) $proposal->candidate_hash) {
            return $newHash;
        }

        $conn->transaction(static function () use ($conn, $proposalId, $authorUserId, $trimmed, $newHash): void {
            $conn->table('translation_proposals')->where('id', $proposalId)->update([
                'proposed_text' => $trimmed,
                'candidate_hash' => $newHash,
                'human_approve_count' => 0,
                'human_reject_count' => 0,
                'ai_verdict' => null,
                'status' => 'voting',
                'updated_at' => now(),
            ]);

            $conn->table('translation_review_events')->insert([
                'proposal_id' => $proposalId,
                'actor_user_id' => $authorUserId,
                'event_type' => 'candidate_text_changed_votes_reset',
                'payload_json' => json_encode(['new_candidate_hash' => $newHash], JSON_THROW_ON_ERROR),
                'created_at' => now(),
            ]);
        });

        return $newHash;
    }

    /**
     * Cast a human vote: forbids self-voting and ignores duplicate votes for the same candidate_hash.
     *
     * @return array{counted: bool, approve_count: int, reject_count: int}
     */
    public function vote(int $proposalId, int $voterUserId, string $vote, ?string $reason = null, ?string $ipHash = null): array
    {
        if (! in_array($vote, ['approve', 'reject'], true)) {
            throw new InvalidArgumentException("Invalid vote [{$vote}].");
        }

        $this->assertUserNotSuspended($voterUserId);
        $conn = DB::connection('pgsql_direct');

        return $conn->transaction(static function () use ($conn, $proposalId, $voterUserId, $vote, $reason, $ipHash): array {
            $proposal = $conn->table('translation_proposals')->where('id', $proposalId)->lockForUpdate()->first();
            if ($proposal === null) {
                throw new RuntimeException('Proposal not found.', 404);
            }

            if ((int) $proposal->author_user_id === $voterUserId) {
                throw new InvalidArgumentException('Authors cannot vote on their own translation proposal.');
            }

            if (in_array((string) $proposal->status, ['published', 'rejected', 'revoked'], true)) {
                throw new RuntimeException('Voting is closed for this proposal.', 409);
            }

            $hash = (string) $proposal->candidate_hash;

            $inserted = $conn->table('translation_votes')->insertOrIgnore([
                'proposal_id' => $proposalId,
                'voter_user_id' => $voterUserId,
                'candidate_hash' => $hash,
                'vote' => $vote,
                'reason' => $reason,
                'voter_ip_hash' => $ipHash,
                'created_at' => now(),
            ]);

            $approveCount = $conn->table('translation_votes')
                ->where('proposal_id', $proposalId)
                ->where('candidate_hash', $hash)
                ->where('vote', 'approve')
                ->count();

            $rejectCount = $conn->table('translation_votes')
                ->where('proposal_id', $proposalId)
                ->where('candidate_hash', $hash)
                ->where('vote', 'reject')
                ->count();

            $conn->table('translation_proposals')->where('id', $proposalId)->update([
                'human_approve_count' => $approveCount,
                'human_reject_count' => $rejectCount,
                'updated_at' => now(),
            ]);

            return [
                'counted' => $inserted > 0,
                'approve_count' => $approveCount,
                'reject_count' => $rejectCount,
            ];
        });
    }

    /**
     * @param  list<string>  $findings
     */
    public function recordAiReview(
        int $proposalId,
        string $candidateHash,
        string $vendor,
        string $model,
        string $verdict,
        ?float $confidenceScore = null,
        array $findings = [],
        int $promptTokens = 0,
        int $completionTokens = 0,
        int $costMicros = 0,
        string $reviewType = 'independent_review',
    ): int {
        if (! in_array($verdict, ['pass', 'fail', 'timeout', 'error'], true)) {
            throw new InvalidArgumentException("Invalid AI verdict [{$verdict}].");
        }

        $conn = DB::connection('pgsql_direct');
        $reviewId = (int) $conn->table('translation_ai_reviews')->insertGetId([
            'proposal_id' => $proposalId,
            'candidate_hash' => $candidateHash,
            'vendor' => $vendor,
            'model' => $model,
            'review_type' => $reviewType,
            'verdict' => $verdict,
            'confidence_score' => $confidenceScore,
            'findings_json' => json_encode($findings, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'prompt_tokens' => $promptTokens,
            'completion_tokens' => $completionTokens,
            'cost_micros' => $costMicros,
            'created_at' => now(),
        ]);

        $conn->table('translation_proposals')
            ->where('id', $proposalId)
            ->where('candidate_hash', $candidateHash)
            ->update([
                'ai_verdict' => $verdict,
                'updated_at' => now(),
            ]);

        return $reviewId;
    }

    public function currentPublicationVersion(int $targetId): int
    {
        return (int) (DB::connection('pgsql_direct')
            ->table('translation_publications')
            ->where('target_id', $targetId)
            ->value('publication_version') ?? 0);
    }

    private function assertUserNotSuspended(int $userId): void
    {
        $profile = DB::connection('pgsql_direct')
            ->table('contributor_profiles')
            ->where('user_id', $userId)
            ->first(['is_suspended', 'suspended_until']);

        if ($profile !== null && (bool) $profile->is_suspended) {
            if ($profile->suspended_until === null || now()->lt($profile->suspended_until)) {
                throw new RuntimeException('Contributor account is suspended.', 403);
            }
        }
    }
}
