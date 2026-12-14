<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class GradingAndClassificationTermsSeeder extends Seeder
{
    public function run(): void
    {
        self::seedOnConnection('pgsql_direct');
    }

    public static function seedOnConnection(string $connection = 'pgsql_direct'): void
    {
        $conn = DB::connection($connection);

        $gradeTerms = [
            ['code' => 'sahih', 'original_term' => 'صحيح', 'normalization_version' => 'v1', 'display_family' => 'sahih'],
            ['code' => 'sahih_li_zatihi', 'original_term' => 'صحيح لذاته', 'normalization_version' => 'v1', 'display_family' => 'sahih'],
            ['code' => 'sahih_li_gayrihi', 'original_term' => 'صحيح لغيره', 'normalization_version' => 'v1', 'display_family' => 'sahih'],
            ['code' => 'hasen', 'original_term' => 'حسن', 'normalization_version' => 'v1', 'display_family' => 'hasen'],
            ['code' => 'hasen_li_zatihi', 'original_term' => 'حسن لذاته', 'normalization_version' => 'v1', 'display_family' => 'hasen'],
            ['code' => 'hasen_li_gayrihi', 'original_term' => 'حسن لغيره', 'normalization_version' => 'v1', 'display_family' => 'hasen'],
            ['code' => 'hasen_sahih', 'original_term' => 'حسن صحيح', 'normalization_version' => 'v1', 'display_family' => 'sahih'],
            ['code' => 'daif', 'original_term' => 'ضعيف', 'normalization_version' => 'v1', 'display_family' => 'daif'],
            ['code' => 'daif_jiddan', 'original_term' => 'شديد الضعف', 'normalization_version' => 'v1', 'display_family' => 'daif'],
            ['code' => 'mawdu', 'original_term' => 'موضوع', 'normalization_version' => 'v1', 'display_family' => 'mawdu'],
            ['code' => 'other', 'original_term' => 'أخرى', 'normalization_version' => 'v1', 'display_family' => 'other'],
        ];

        $conn->table('grade_terms')->upsert(
            $gradeTerms,
            ['code'],
            ['original_term', 'normalization_version', 'display_family']
        );

        $classificationTerms = [
            ['axis' => 'attribution', 'code' => 'marfu', 'localized_labels' => json_encode(['ar' => 'مرفوع', 'tr' => 'Merfû', 'en' => 'Marfu'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'source' => 'core'],
            ['axis' => 'attribution', 'code' => 'mawquf', 'localized_labels' => json_encode(['ar' => 'موقوف', 'tr' => 'Mevkûf', 'en' => 'Mawquf'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'source' => 'core'],
            ['axis' => 'attribution', 'code' => 'maqtu', 'localized_labels' => json_encode(['ar' => 'مقطوع', 'tr' => 'Maktû', 'en' => 'Maqtu'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'source' => 'core'],
            ['axis' => 'qudsi', 'code' => 'qudsi', 'localized_labels' => json_encode(['ar' => 'قدسي', 'tr' => 'Kudsî', 'en' => 'Qudsi'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'source' => 'core'],
            ['axis' => 'transmission_volume', 'code' => 'mutawatir', 'localized_labels' => json_encode(['ar' => 'متواتر', 'tr' => 'Mütevâtir', 'en' => 'Mutawatir'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'source' => 'core'],
            ['axis' => 'transmission_volume', 'code' => 'ahad', 'localized_labels' => json_encode(['ar' => 'آحاد', 'tr' => 'Âhâd', 'en' => 'Ahad'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'source' => 'core'],
            ['axis' => 'speech_action', 'code' => 'qawli', 'localized_labels' => json_encode(['ar' => 'قولي', 'tr' => 'Kavlî', 'en' => 'Qawli'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'source' => 'core'],
            ['axis' => 'speech_action', 'code' => 'fili', 'localized_labels' => json_encode(['ar' => 'فعلي', 'tr' => 'Fiilî', 'en' => 'Fili'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'source' => 'core'],
            ['axis' => 'speech_action', 'code' => 'taqriri', 'localized_labels' => json_encode(['ar' => 'تقريري', 'tr' => 'Takrîrî', 'en' => 'Taqriri'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'source' => 'core'],
            ['axis' => 'continuity', 'code' => 'muttasil', 'localized_labels' => json_encode(['ar' => 'متصل', 'tr' => 'Muttasıl', 'en' => 'Muttasil'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'source' => 'core'],
            ['axis' => 'continuity', 'code' => 'munqati', 'localized_labels' => json_encode(['ar' => 'منقطع', 'tr' => 'Munkatı', 'en' => 'Munqati'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'source' => 'core'],
            ['axis' => 'continuity', 'code' => 'mursal', 'localized_labels' => json_encode(['ar' => 'مرسل', 'tr' => 'Mürsel', 'en' => 'Mursal'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'source' => 'core'],
            ['axis' => 'defect', 'code' => 'muallal', 'localized_labels' => json_encode(['ar' => 'معلل', 'tr' => 'Muallel', 'en' => 'Muallal'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'source' => 'core'],
            ['axis' => 'defect', 'code' => 'shadh', 'localized_labels' => json_encode(['ar' => 'شاذ', 'tr' => 'Şâz', 'en' => 'Shadh'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'source' => 'core'],
        ];

        $conn->table('classification_terms')->upsert(
            $classificationTerms,
            ['axis', 'code'],
            ['localized_labels', 'source']
        );

        $evalTerms = [
            ['code' => 'thiqah', 'original_term' => 'ثقة', 'taxonomy' => 'jarh_tadil', 'version' => 'v1'],
            ['code' => 'saduq', 'original_term' => 'صدوق', 'taxonomy' => 'jarh_tadil', 'version' => 'v1'],
            ['code' => 'la_basa_bihi', 'original_term' => 'لا بأس به', 'taxonomy' => 'jarh_tadil', 'version' => 'v1'],
            ['code' => 'laysa_bil_qawi', 'original_term' => 'ليس بالقوي', 'taxonomy' => 'jarh_tadil', 'version' => 'v1'],
            ['code' => 'daif', 'original_term' => 'ضعيف', 'taxonomy' => 'jarh_tadil', 'version' => 'v1'],
            ['code' => 'matruk', 'original_term' => 'متروك', 'taxonomy' => 'jarh_tadil', 'version' => 'v1'],
            ['code' => 'munkar', 'original_term' => 'منكر الحديث', 'taxonomy' => 'jarh_tadil', 'version' => 'v1'],
            ['code' => 'majhul', 'original_term' => 'مجهول', 'taxonomy' => 'jarh_tadil', 'version' => 'v1'],
            ['code' => 'majhul_hal', 'original_term' => 'مجهول الحال', 'taxonomy' => 'jarh_tadil', 'version' => 'v1'],
            ['code' => 'la_yuraf', 'original_term' => 'لا يعرف', 'taxonomy' => 'jarh_tadil', 'version' => 'v1'],
            ['code' => 'kadhdhab', 'original_term' => 'كذاب', 'taxonomy' => 'jarh_tadil', 'version' => 'v1'],
            ['code' => 'other', 'original_term' => 'قول عام', 'taxonomy' => 'jarh_tadil', 'version' => 'v1'],
        ];

        $conn->table('narrator_evaluation_terms')->upsert(
            $evalTerms,
            ['code'],
            ['original_term', 'taxonomy', 'version']
        );
    }
}
