<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class QuranDivisionTypesSeeder extends Seeder
{
    public function run(): void
    {
        self::seedOnConnection('pgsql_direct');
    }

    public static function seedOnConnection(string $connection = 'pgsql_direct'): void
    {
        $types = [
            ['code' => 'juz', 'localized_labels' => json_encode(['ar' => 'جزء', 'tr' => 'Cüz', 'en' => 'Juz'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)],
            ['code' => 'hizb', 'localized_labels' => json_encode(['ar' => 'حزب', 'tr' => 'Hizb', 'en' => 'Hizb'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)],
            ['code' => 'rub_al_hizb', 'localized_labels' => json_encode(['ar' => 'ربع الحزب', 'tr' => 'Rub-i Hizb', 'en' => 'Rub al-Hizb'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)],
            ['code' => 'manzil', 'localized_labels' => json_encode(['ar' => 'منزل', 'tr' => 'Menzil', 'en' => 'Manzil'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)],
            ['code' => 'ruku', 'localized_labels' => json_encode(['ar' => 'ركوع', 'tr' => 'Rükû', 'en' => 'Ruku'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)],
            ['code' => 'page', 'localized_labels' => json_encode(['ar' => 'صفحة', 'tr' => 'Sayfa', 'en' => 'Page'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)],
        ];

        DB::connection($connection)->table('quran_division_types')->upsert(
            $types,
            ['code'],
            ['localized_labels']
        );
    }
}
