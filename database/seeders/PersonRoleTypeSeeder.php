<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Locale;
use App\Models\PersonRoleType;
use App\Models\PersonRoleTypeTranslation;
use Illuminate\Database\Seeder;

class PersonRoleTypeSeeder extends Seeder
{
    public function run(): void
    {
        $now = now();

        $definitions = [
            'companion' => ['tr' => 'Sahâbî', 'en' => 'Companion', 'ar' => 'صحابي'],
            'narrator' => ['tr' => 'Râvi', 'en' => 'Narrator', 'ar' => 'راوٍ'],
            'author' => ['tr' => 'Müellif', 'en' => 'Author', 'ar' => 'مؤلف'],
            'muhaddith' => ['tr' => 'Muhaddis', 'en' => 'Hadith Scholar', 'ar' => 'محدث'],
            'muhaqqiq' => ['tr' => 'Muhakkik', 'en' => 'Critical Editor', 'ar' => 'محقق'],
            'faqih' => ['tr' => 'Fakih', 'en' => 'Jurist', 'ar' => 'فقيه'],
            'reciter' => ['tr' => 'Kârî', 'en' => 'Reciter', 'ar' => 'قارئ'],
            'translator' => ['tr' => 'Mütercim', 'en' => 'Translator', 'ar' => 'مترجم'],
            'critic' => ['tr' => 'Münekkid (Cerh ve Ta’dîl)', 'en' => 'Rijal Critic', 'ar' => 'ناقد'],
        ];

        $payload = array_map(static fn (string $code): array => [
            'code' => $code,
            'state' => 'active',
            'created_at' => $now,
        ], array_keys($definitions));

        PersonRoleType::query()->upsert($payload, ['code'], ['state']);

        $locales = Locale::query()->whereIn('code', ['tr', 'en', 'ar'])->pluck('id', 'code');
        if ($locales->isEmpty()) {
            return;
        }

        $roleIds = PersonRoleType::query()->pluck('id', 'code');
        $translationRows = [];

        foreach ($definitions as $code => $labels) {
            $roleId = $roleIds[$code] ?? null;
            if ($roleId === null) {
                continue;
            }

            foreach ($labels as $localeCode => $label) {
                $localeId = $locales[$localeCode] ?? null;
                if ($localeId === null) {
                    continue;
                }

                $translationRows[] = [
                    'role_type_id' => $roleId,
                    'locale_id' => $localeId,
                    'label' => $label,
                ];
            }
        }

        if ($translationRows !== []) {
            PersonRoleTypeTranslation::query()->upsert(
                $translationRows,
                ['role_type_id', 'locale_id'],
                ['label'],
            );
        }
    }
}
