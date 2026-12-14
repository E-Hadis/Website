<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DisciplineSeeder extends Seeder
{
    public function run(): void
    {
        self::seedOnConnection('pgsql_direct');
    }

    public static function seedOnConnection(string $connection = 'pgsql_direct'): void
    {
        $conn = DB::connection($connection);
        $codes = ['tafsir', 'hadith', 'fiqh', 'aqidah', 'sirah', 'usul_al_fiqh', 'ulum_al_quran', 'ulum_al_hadith'];

        foreach ($codes as $code) {
            $exists = $conn->table('disciplines')->where('code', $code)->exists();
            if (! $exists) {
                $conn->table('disciplines')->insert([
                    'public_id' => (string) Str::uuid(),
                    'code' => $code,
                    'state' => 'active',
                ]);
            }
        }
    }
}
