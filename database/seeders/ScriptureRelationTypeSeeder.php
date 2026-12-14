<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class ScriptureRelationTypeSeeder extends Seeder
{
    public function run(): void
    {
        self::seedOnConnection('pgsql_direct');
    }

    public static function seedOnConnection(string $connection = 'pgsql_direct'): void
    {
        $types = [
            // Surah-level types (§4.5.0)
            ['code' => 'mentions_surah', 'target_scope' => 'surah', 'directionality' => 'directed', 'evidence_policy' => 'citation_preferred', 'localized_labels' => json_encode(['tr' => 'Sureyi zikreder', 'en' => 'Mentions surah', 'ar' => 'يذكر السورة'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)],
            ['code' => 'explains_surah', 'target_scope' => 'surah', 'directionality' => 'directed', 'evidence_policy' => 'citation_required', 'localized_labels' => json_encode(['tr' => 'Sureyi açıklar', 'en' => 'Explains surah', 'ar' => 'يفسر السورة'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)],
            ['code' => 'surah_virtue', 'target_scope' => 'surah', 'directionality' => 'directed', 'evidence_policy' => 'citation_preferred', 'localized_labels' => json_encode(['tr' => 'Sure fazileti', 'en' => 'Surah virtue', 'ar' => 'فضل السورة'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)],
            ['code' => 'surah_ruqyah', 'target_scope' => 'surah', 'directionality' => 'directed', 'evidence_policy' => 'citation_preferred', 'localized_labels' => json_encode(['tr' => 'Rukye/okuma uygulaması', 'en' => 'Surah ruqyah/practice', 'ar' => 'الرقية بالسورة'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)],
            ['code' => 'scholarly_cross_reference', 'target_scope' => 'surah', 'directionality' => 'directed', 'evidence_policy' => 'citation_required', 'localized_labels' => json_encode(['tr' => 'İlmî çapraz atıf', 'en' => 'Scholarly cross-reference', 'ar' => 'إحالة علمية'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)],
            ['code' => 'shared_topic', 'target_scope' => 'surah', 'directionality' => 'symmetric', 'evidence_policy' => 'candidate_only', 'localized_labels' => json_encode(['tr' => 'Ortak konu', 'en' => 'Shared topic', 'ar' => 'موضوع مشترك'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)],

            // Verse-level types (§4.5.0)
            ['code' => 'quotes_verse', 'target_scope' => 'verse', 'directionality' => 'directed', 'evidence_policy' => 'citation_preferred', 'localized_labels' => json_encode(['tr' => 'Ayeti iktibas eder', 'en' => 'Quotes verse', 'ar' => 'يقتبس الآية'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)],
            ['code' => 'explains_verse', 'target_scope' => 'verse', 'directionality' => 'directed', 'evidence_policy' => 'citation_required', 'localized_labels' => json_encode(['tr' => 'Ayeti tefsir eder', 'en' => 'Explains verse', 'ar' => 'يفسر الآية'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)],
            ['code' => 'revelation_context', 'target_scope' => 'verse', 'directionality' => 'directed', 'evidence_policy' => 'citation_required', 'localized_labels' => json_encode(['tr' => 'Sebeb-i nüzul', 'en' => 'Revelation context', 'ar' => 'سبب النزول'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)],
            ['code' => 'legal_explanation', 'target_scope' => 'verse', 'directionality' => 'directed', 'evidence_policy' => 'citation_required', 'localized_labels' => json_encode(['tr' => 'Fıkhî açıklama', 'en' => 'Legal explanation', 'ar' => 'بيان فقهي'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)],
            ['code' => 'verse_virtue', 'target_scope' => 'verse', 'directionality' => 'directed', 'evidence_policy' => 'citation_preferred', 'localized_labels' => json_encode(['tr' => 'Ayet fazileti', 'en' => 'Verse virtue', 'ar' => 'فضل الآية'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)],
            ['code' => 'verse_practice_context', 'target_scope' => 'verse', 'directionality' => 'directed', 'evidence_policy' => 'citation_preferred', 'localized_labels' => json_encode(['tr' => 'Amelî bağlam', 'en' => 'Practice context', 'ar' => 'سياق عملي'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)],

            // Verse-to-verse types (§4.5.0)
            ['code' => 'explains', 'target_scope' => 'verse_verse', 'directionality' => 'directed', 'evidence_policy' => 'citation_required', 'localized_labels' => json_encode(['tr' => 'Ayeti açıklar', 'en' => 'Explains verse', 'ar' => 'تفسير القرآن بالقرآن'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)],
            ['code' => 'abrogation_claim', 'target_scope' => 'verse_verse', 'directionality' => 'directed', 'evidence_policy' => 'citation_required', 'localized_labels' => json_encode(['tr' => 'Nesih iddiası', 'en' => 'Abrogation claim', 'ar' => 'دعوى النسخ'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)],
            ['code' => 'parallel_narrative', 'target_scope' => 'verse_verse', 'directionality' => 'symmetric', 'evidence_policy' => 'citation_preferred', 'localized_labels' => json_encode(['tr' => 'Paralel kıssa/anlatım', 'en' => 'Parallel narrative', 'ar' => 'قصة متوازية'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)],
        ];

        DB::connection($connection)->table('scripture_relation_types')->upsert(
            $types,
            ['code'],
            ['target_scope', 'directionality', 'evidence_policy', 'localized_labels']
        );
    }
}
