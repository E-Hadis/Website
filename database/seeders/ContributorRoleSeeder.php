<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\ContributorRole;
use App\Models\ContributorRoleTranslation;
use App\Models\Locale;
use Illuminate\Database\Seeder;

class ContributorRoleSeeder extends Seeder
{
    public function run(): void
    {
        $now = now();

        $roles = [
            'author' => ['scope' => 'work', 'labels' => ['tr' => 'Müellif', 'en' => 'Author', 'ar' => 'مؤلف']],
            'co_author' => ['scope' => 'work', 'labels' => ['tr' => 'Ortak Müellif', 'en' => 'Co-Author', 'ar' => 'مؤلف مشارك']],
            'compiler' => ['scope' => 'work', 'labels' => ['tr' => 'Derleyen / Musannif', 'en' => 'Compiler', 'ar' => 'مصنف']],
            'translator' => ['scope' => 'edition', 'labels' => ['tr' => 'Mütercim', 'en' => 'Translator', 'ar' => 'مترجم']],
            'reviser' => ['scope' => 'edition', 'labels' => ['tr' => 'Revize Eden / Müsahhih', 'en' => 'Reviser', 'ar' => 'مراجع']],
            'critical_editor' => ['scope' => 'edition', 'labels' => ['tr' => 'Muhakkik', 'en' => 'Critical Editor', 'ar' => 'محقق']],
            'editor' => ['scope' => 'edition', 'labels' => ['tr' => 'Editör', 'en' => 'Editor', 'ar' => 'محرر']],
            'proofreader' => ['scope' => 'edition', 'labels' => ['tr' => 'Musahhih / Redaktör', 'en' => 'Proofreader', 'ar' => 'مدقق لغوي']],
            'annotator' => ['scope' => 'both', 'labels' => ['tr' => 'Hâşiye / Not Ekleyen', 'en' => 'Annotator', 'ar' => 'محشٍ']],
            'commentator' => ['scope' => 'both', 'labels' => ['tr' => 'Şârih', 'en' => 'Commentator', 'ar' => 'شارح']],
            'abridger' => ['scope' => 'both', 'labels' => ['tr' => 'Muhtasar Hazırlayan', 'en' => 'Abridger', 'ar' => 'مختصر']],
            'reviewer' => ['scope' => 'both', 'labels' => ['tr' => 'Hakem / İnceleyen', 'en' => 'Reviewer', 'ar' => 'مقيم']],
            'transcriber' => ['scope' => 'edition', 'labels' => ['tr' => 'Müstensih / Dizgi', 'en' => 'Transcriber', 'ar' => 'ناسخ']],
        ];

        $payload = [];
        foreach ($roles as $code => $meta) {
            $payload[] = [
                'code' => $code,
                'scope_policy' => $meta['scope'],
                'state' => 'active',
                'created_at' => $now,
            ];
        }

        ContributorRole::query()->upsert($payload, ['code'], ['scope_policy', 'state']);

        $locales = Locale::query()->whereIn('code', ['tr', 'en', 'ar'])->pluck('id', 'code');
        if ($locales->isEmpty()) {
            return;
        }

        $roleIds = ContributorRole::query()->pluck('id', 'code');
        $translations = [];

        foreach ($roles as $code => $meta) {
            $roleId = $roleIds[$code] ?? null;
            if ($roleId === null) {
                continue;
            }

            foreach ($meta['labels'] as $localeCode => $label) {
                $localeId = $locales[$localeCode] ?? null;
                if ($localeId === null) {
                    continue;
                }

                $translations[] = [
                    'role_id' => $roleId,
                    'locale_id' => $localeId,
                    'label' => $label,
                ];
            }
        }

        if ($translations !== []) {
            ContributorRoleTranslation::query()->upsert(
                $translations,
                ['role_id', 'locale_id'],
                ['label'],
            );
        }
    }
}
