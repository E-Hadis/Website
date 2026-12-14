<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class TransmissionTermSeeder extends Seeder
{
    public function run(): void
    {
        self::seedOnConnection('pgsql_direct');
    }

    public static function seedOnConnection(string $connection = 'pgsql_direct'): void
    {
        $terms = [
            ['code' => 'haddathana', 'original_ar' => 'حدثنا', 'localized_labels' => json_encode(['ar' => 'حدثنا', 'tr' => 'Haddesenâ', 'en' => 'Narrated to us'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)],
            ['code' => 'akhbarana', 'original_ar' => 'أخبرنا', 'localized_labels' => json_encode(['ar' => 'أخبرنا', 'tr' => 'Ahberenâ', 'en' => 'Informed us'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)],
            ['code' => 'an', 'original_ar' => 'عن', 'localized_labels' => json_encode(['ar' => 'عن', 'tr' => 'An', 'en' => 'From'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)],
            ['code' => 'samitu', 'original_ar' => 'سمعت', 'localized_labels' => json_encode(['ar' => 'سمعت', 'tr' => 'Semi‘tu', 'en' => 'I heard'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)],
            ['code' => 'qala', 'original_ar' => 'قال', 'localized_labels' => json_encode(['ar' => 'قال', 'tr' => 'Kâle', 'en' => 'He said'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)],
            ['code' => 'anbaana', 'original_ar' => 'أنبأنا', 'localized_labels' => json_encode(['ar' => 'أنبأنا', 'tr' => 'Enbeenâ', 'en' => 'Reported to us'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)],
            ['code' => 'other', 'original_ar' => 'غير محدد', 'localized_labels' => json_encode(['ar' => 'غير محدد', 'tr' => 'Belirtilmemiş', 'en' => 'Unspecified'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)],
        ];

        DB::connection($connection)->table('transmission_terms')->upsert(
            $terms,
            ['code'],
            ['original_ar', 'localized_labels']
        );
    }
}
