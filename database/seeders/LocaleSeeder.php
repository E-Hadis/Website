<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Locale;
use App\Support\LocaleCode;
use Illuminate\Database\Seeder;

class LocaleSeeder extends Seeder
{
    public function run(): void
    {
        $now = now();

        $rows = [
            ['code' => 'tr', 'name' => 'Turkish', 'native_name' => 'Türkçe', 'direction' => 'ltr', 'enabled' => true],
            ['code' => 'en', 'name' => 'English', 'native_name' => 'English', 'direction' => 'ltr', 'enabled' => true],
            ['code' => 'ar', 'name' => 'Arabic', 'native_name' => 'العربية', 'direction' => 'rtl', 'enabled' => true],
            ['code' => 'de', 'name' => 'German', 'native_name' => 'Deutsch', 'direction' => 'ltr', 'enabled' => false],
            ['code' => 'fr', 'name' => 'French', 'native_name' => 'Français', 'direction' => 'ltr', 'enabled' => false],
            ['code' => 'id', 'name' => 'Indonesian', 'native_name' => 'Bahasa Indonesia', 'direction' => 'ltr', 'enabled' => false],
            ['code' => 'ur', 'name' => 'Urdu', 'native_name' => 'اردو', 'direction' => 'rtl', 'enabled' => false],
        ];

        $payload = array_map(static fn (array $row): array => [
            'code' => LocaleCode::normalize($row['code']),
            'name' => $row['name'],
            'native_name' => $row['native_name'],
            'direction' => $row['direction'],
            'enabled' => $row['enabled'],
            'created_at' => $now,
            'updated_at' => $now,
        ], $rows);

        Locale::query()->upsert($payload, ['code'], ['name', 'native_name', 'direction', 'enabled', 'updated_at']);
    }
}
