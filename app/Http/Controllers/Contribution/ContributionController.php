<?php

declare(strict_types=1);

namespace App\Http\Controllers\Contribution;

use App\Services\Contribution\ProposalService;
use App\Services\Http\ResponseDelivery;
use Illuminate\Http\Request;
use Illuminate\Http\StreamedEvent;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

final class ContributionController
{
    public function __construct(
        private readonly ProposalService $proposals,
        private readonly ResponseDelivery $delivery,
    ) {}

    public function storeProposal(Request $request, string $locale): Response
    {
        $user = $request->user();
        if ($user === null) {
            return response()->json(['error' => 'unauthenticated'], 401, ['Cache-Control' => 'private, no-store']);
        }

        $targetId = (int) $request->input('target_id', 0);
        $text = (string) $request->input('proposed_text', '');
        $riskTier = (string) $request->input('risk_tier', 'standard');
        $expectedBase = $request->has('base_publication_version') ? (int) $request->input('base_publication_version') : null;

        try {
            $res = $this->proposals->submit($targetId, (int) $user->id, $text, $riskTier, $expectedBase);
        } catch (InvalidArgumentException $e) {
            return response()->json(['error' => 'invalid_proposal', 'message' => $e->getMessage()], 422, ['Cache-Control' => 'private, no-store']);
        } catch (RuntimeException $e) {
            $code = in_array($e->getCode(), [403, 404, 409], true) ? $e->getCode() : 422;

            return response()->json(['error' => 'proposal_rejected', 'message' => $e->getMessage()], $code, ['Cache-Control' => 'private, no-store']);
        }

        return response()->json($res, 201, ['Cache-Control' => 'private, no-store']);
    }

    public function castVote(Request $request, string $locale, int $proposalId): Response
    {
        $user = $request->user();
        if ($user === null) {
            return response()->json(['error' => 'unauthenticated'], 401, ['Cache-Control' => 'private, no-store']);
        }

        $vote = (string) $request->input('vote', '');
        $reason = $request->has('reason') ? (string) $request->input('reason') : null;

        try {
            $res = $this->proposals->vote($proposalId, (int) $user->id, $vote, $reason, hash('sha256', (string) $request->ip()));
        } catch (InvalidArgumentException $e) {
            return response()->json(['error' => 'invalid_vote', 'message' => $e->getMessage()], 422, ['Cache-Control' => 'private, no-store']);
        } catch (RuntimeException $e) {
            $code = in_array($e->getCode(), [403, 404, 409], true) ? $e->getCode() : 422;

            return response()->json(['error' => 'vote_rejected', 'message' => $e->getMessage()], $code, ['Cache-Control' => 'private, no-store']);
        }

        return response()->json($res, 200, ['Cache-Control' => 'private, no-store']);
    }

    /**
     * Private SSE progress stream for a contribution proposal (TASK-0605).
     * Never holds an open DB transaction; private, no-store; requires authenticated user.
     */
    public function streamProgress(Request $request, string $locale, int $proposalId): Response
    {
        $user = $request->user();
        if ($user === null) {
            return response()->json(['error' => 'unauthenticated'], 401, ['Cache-Control' => 'private, no-store']);
        }

        $proposal = DB::connection('pgsql_direct')
            ->table('translation_proposals')
            ->where('id', $proposalId)
            ->first(['id', 'status', 'human_approve_count', 'human_reject_count', 'ai_verdict', 'candidate_hash']);

        if ($proposal === null) {
            return response()->json(['error' => 'not_found'], 404, ['Cache-Control' => 'private, no-store']);
        }

        $snapshot = [
            'proposal_id' => (int) $proposal->id,
            'status' => (string) $proposal->status,
            'human_approve_count' => (int) $proposal->human_approve_count,
            'human_reject_count' => (int) $proposal->human_reject_count,
            'ai_verdict' => $proposal->ai_verdict,
            'candidate_hash' => (string) $proposal->candidate_hash,
        ];

        return $this->delivery->sse($request, static function () use ($snapshot): iterable {
            yield new StreamedEvent(
                event: 'proposal.status',
                data: json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            );
        });
    }
}
