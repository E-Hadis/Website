<?php

declare(strict_types=1);

namespace App\Services\Contribution;

use Illuminate\Support\Facades\DB;

final class ContributionPolicyService
{
    public function activePolicy(): object
    {
        $conn = DB::connection('pgsql_direct');
        $policy = $conn->table('contribution_policies')->where('is_active', true)->first();

        if ($policy !== null) {
            return $policy;
        }

        $id = $conn->table('contribution_policies')->insertGetId([
            'version' => 1,
            'min_human_votes' => (int) config('contributions.min_human_votes', 20),
            'require_ai_pass' => true,
            'require_scholar_for_high_risk' => true,
            'min_account_age_days' => 0,
            'daily_proposal_limit' => 25,
            'daily_vote_limit' => 100,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $conn->table('contribution_policies')->where('id', $id)->firstOrFail();
    }
}
