<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class QiraatAndTransliterationSeeder extends Seeder
{
    public function run(): void
    {
        self::seedOnConnection('pgsql_direct');
    }

    public static function seedOnConnection(string $connection = 'pgsql_direct'): void
    {
        $conn = DB::connection($connection);

        $conn->table('quran_qiraat')->upsert([
            ['code' => 'asim', 'original_name' => 'عاصم الكوفي'],
            ['code' => 'nafi', 'original_name' => 'نافع المدني'],
        ], ['code'], ['original_name']);

        $asimId = (int) $conn->table('quran_qiraat')->where('code', 'asim')->value('id');
        $nafiId = (int) $conn->table('quran_qiraat')->where('code', 'nafi')->value('id');

        $conn->table('quran_riwayat')->upsert([
            ['qiraat_id' => $asimId, 'code' => 'hafs_an_asim', 'original_name' => 'حفص عن عاصم', 'text_version_riwaya_code' => 'hafs'],
            ['qiraat_id' => $asimId, 'code' => 'shuba_an_asim', 'original_name' => 'شعبة عن عاصم', 'text_version_riwaya_code' => 'shuba'],
            ['qiraat_id' => $nafiId, 'code' => 'warsh_an_nafi', 'original_name' => 'ورش عن نافع', 'text_version_riwaya_code' => 'warsh'],
            ['qiraat_id' => $nafiId, 'code' => 'qalun_an_nafi', 'original_name' => 'قالون عن نافع', 'text_version_riwaya_code' => 'qalun'],
        ], ['code'], ['qiraat_id', 'original_name', 'text_version_riwaya_code']);

        $trLocaleId = (int) $conn->table('locales')->where('code', 'tr')->value('id');
        if ($trLocaleId === 0) {
            $trLocaleId = (int) $conn->table('locales')->insertGetId([
                'code' => 'tr',
                'name' => 'Turkish',
                'direction' => 'ltr',
                'enabled' => true,
            ]);
        }

        $conn->table('transliteration_schemes')->upsert([
            [
                'code' => 'tr_latn_diyanet_v1',
                'locale_id' => $trLocaleId,
                'script_code' => 'Latn',
                'rules_version' => 'v1',
                'description' => 'Turkish Latin phonetic reading of Arabic Qur\'an text',
            ],
        ], ['code'], ['locale_id', 'script_code', 'rules_version', 'description']);
    }
}
