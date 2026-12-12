<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Locale;
use App\Models\LocalizedRouteSegment;
use Illuminate\Database\Seeder;

class LocalizedRouteSegmentSeeder extends Seeder
{
    /** @var array<string, array<string, string>> */
    public const DEFAULT_SEGMENTS = [
        'tr' => [
            'surah' => 'kuran',
            'hadith' => 'hadis',
            'person' => 'raviler',
            'work' => 'eserler',
            'topic' => 'konular',
            'commentary' => 'serhler',
            'search' => 'ara',
            'prayer_times' => 'namaz-vakitleri',
            'docs' => 'dokumantasyon',
        ],
        'en' => [
            'surah' => 'quran',
            'hadith' => 'hadith',
            'person' => 'narrators',
            'work' => 'works',
            'topic' => 'topics',
            'commentary' => 'commentaries',
            'search' => 'search',
            'prayer_times' => 'prayer-times',
            'docs' => 'docs',
        ],
        'ar' => [
            'surah' => 'quran',
            'hadith' => 'hadith',
            'person' => 'narrators',
            'work' => 'works',
            'topic' => 'topics',
            'commentary' => 'commentaries',
            'search' => 'search',
            'prayer_times' => 'prayer-times',
            'docs' => 'docs',
        ],
        'de' => [
            'surah' => 'koran',
            'hadith' => 'hadith',
            'person' => 'ueberlieferer',
            'work' => 'werke',
            'topic' => 'themen',
            'commentary' => 'kommentare',
            'search' => 'suche',
            'prayer_times' => 'gebetszeiten',
            'docs' => 'dokumentation',
        ],
    ];

    public function run(): void
    {
        (new LocaleSeeder)->run();

        $locales = Locale::query()->pluck('id', 'code');
        $now = now();
        $rows = [];

        foreach (self::DEFAULT_SEGMENTS as $localeCode => $map) {
            $localeId = $locales[$localeCode] ?? null;
            if (! is_int($localeId)) {
                continue;
            }

            foreach ($map as $entityType => $segment) {
                $rows[] = [
                    'locale_id' => $localeId,
                    'entity_type' => $entityType,
                    'segment' => $segment,
                    'normalized_segment' => mb_strtolower($segment, 'UTF-8'),
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        if ($rows !== []) {
            LocalizedRouteSegment::query()->upsert(
                $rows,
                ['locale_id', 'entity_type'],
                ['segment', 'normalized_segment', 'updated_at']
            );
        }
    }
}
