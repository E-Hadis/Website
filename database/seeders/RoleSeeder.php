<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Role;
use Illuminate\Database\Seeder;

class RoleSeeder extends Seeder
{
    public function run(): void
    {
        $now = now();

        $roles = [
            ['code' => Role::READER, 'description' => 'Authenticated public reader with private bookmarks and preferences.'],
            ['code' => Role::CONTRIBUTOR, 'description' => 'Email-verified contributor able to submit proposals and community votes.'],
            ['code' => Role::LANGUAGE_REVIEWER, 'description' => 'Verified reviewer authorized to approve linguistic/translation quality.'],
            ['code' => Role::SCHOLAR_REVIEWER, 'description' => 'Scholarly domain reviewer authorized for high-risk texts and attributions.'],
            ['code' => Role::MODERATOR, 'description' => 'Community and editorial queue moderator.'],
            ['code' => Role::ADMIN, 'description' => 'System administrator (requires confirmed TOTP MFA).'],
        ];

        $payload = array_map(static fn (array $role): array => [
            'code' => $role['code'],
            'description' => $role['description'],
            'created_at' => $now,
        ], $roles);

        Role::query()->upsert($payload, ['code'], ['description']);
    }
}
