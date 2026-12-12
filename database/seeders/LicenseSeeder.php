<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\License;
use Illuminate\Database\Seeder;

class LicenseSeeder extends Seeder
{
    public function run(): void
    {
        $now = now();

        $rows = [
            [
                'code' => 'CC-BY-4.0',
                'name' => 'Creative Commons Attribution 4.0 International',
                'url' => 'https://creativecommons.org/licenses/by/4.0/',
                'attribution_required' => true,
                'attribution_text' => 'Attribution required per CC BY 4.0 terms.',
                'terms_summary' => 'Redistribution and adaptation permitted with attribution and change indication.',
                'commercial_allowed' => true,
                'derivatives_allowed' => true,
                'reviewed_at' => $now,
            ],
            [
                'code' => 'MIT',
                'name' => 'MIT License',
                'url' => 'https://opensource.org/licenses/MIT',
                'attribution_required' => true,
                'attribution_text' => 'Copyright notice and MIT permission notice must be preserved.',
                'terms_summary' => 'Permissive open-source software license.',
                'commercial_allowed' => true,
                'derivatives_allowed' => true,
                'reviewed_at' => $now,
            ],
            [
                'code' => 'CC0-1.0',
                'name' => 'Creative Commons Zero v1.0 Universal',
                'url' => 'https://creativecommons.org/publicdomain/zero/1.0/',
                'attribution_required' => false,
                'attribution_text' => null,
                'terms_summary' => 'Public domain dedication.',
                'commercial_allowed' => true,
                'derivatives_allowed' => true,
                'reviewed_at' => $now,
            ],
            [
                'code' => 'rights-pending',
                'name' => 'Rights Verification Pending',
                'url' => null,
                'attribution_required' => true,
                'attribution_text' => 'Pending source and distribution rights verification.',
                'terms_summary' => 'Not eligible for public distribution until reviewed.',
                'commercial_allowed' => null,
                'derivatives_allowed' => null,
                'reviewed_at' => null,
            ],
        ];

        $payload = array_map(static fn (array $row): array => array_merge($row, [
            'created_at' => $now,
            'updated_at' => $now,
        ]), $rows);

        License::query()->upsert(
            $payload,
            ['code'],
            ['name', 'url', 'attribution_required', 'attribution_text', 'terms_summary', 'commercial_allowed', 'derivatives_allowed', 'reviewed_at', 'updated_at'],
        );
    }
}
