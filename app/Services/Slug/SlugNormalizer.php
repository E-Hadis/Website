<?php

declare(strict_types=1);

namespace App\Services\Slug;

use Normalizer;

final class SlugNormalizer
{
    /** @var list<string> */
    public const RESERVED_SLUGS = [
        'id',
        'ara',
        'search',
        'oku',
        'read',
        'karsilastir',
        'compare',
        'sayfa',
        'page',
        'dil',
        'lang',
        'dinle',
        'listen',
        'dokumantasyon',
        'docs',
        'mealler',
        'tercumeler',
        'translations',
        'tefsirler',
        'tafsirs',
        'serhler',
        'commentaries',
        'hadisler',
        'hadiths',
        'ilgili-hadisler',
        'related-hadiths',
        'sureler',
        'surahs',
        'ayetler',
        'verses',
        'konular',
        'topics',
        'isnad',
        'rivayetler',
        'narrations',
        'kaynak',
        'sources',
        'kapsam',
        'scope',
        'iliski',
        'relation',
        'kari',
        'reciter',
        'nuzul-sirasi',
        'revelation-order',
        'cuz',
        'juz',
        'tarih',
        'date',
        'giris',
        'cikis',
        'hesap',
        'katki',
        'yonetim',
        'login',
        'logout',
        'account',
        'contribute',
        'admin',
        '_health',
        '_internal',
        '_test',
    ];

    /** @var array<string, string> */
    private const TURKISH_MAP = [
        'İ' => 'i',
        'I' => 'i',
        'ı' => 'i',
        'Ş' => 's',
        'ş' => 's',
        'Ğ' => 'g',
        'ğ' => 'g',
        'Ü' => 'u',
        'ü' => 'u',
        'Ö' => 'o',
        'ö' => 'o',
        'Ç' => 'c',
        'ç' => 'c',
        'Â' => 'a',
        'â' => 'a',
        'Î' => 'i',
        'î' => 'i',
        'Û' => 'u',
        'û' => 'u',
    ];

    public function assertSafeInput(string $raw): void
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $raw) === 1) {
            throw new InvalidSlugException('Slug contains forbidden control characters.');
        }

        if (str_contains($raw, '/') || str_contains($raw, '\\') || str_contains($raw, '?') || str_contains($raw, '#')) {
            throw new InvalidSlugException('Slug contains forbidden path or query delimiters.');
        }

        $lower = strtolower($raw);
        if (str_contains($lower, '%2f') || str_contains($lower, '%5c') || str_contains($lower, '..') || trim($raw) === '.') {
            throw new InvalidSlugException('Slug contains forbidden path traversal sequence.');
        }
    }

    public function normalize(string $raw, string $locale = 'en', bool $transliterateTurkish = true): string
    {
        $this->assertSafeInput($raw);

        $nfc = Normalizer::normalize(trim($raw), Normalizer::FORM_C);
        $value = is_string($nfc) ? $nfc : trim($raw);

        $shortLocale = strtolower(explode('-', $locale)[0]);
        if ($transliterateTurkish && $shortLocale === 'tr') {
            $value = strtr($value, self::TURKISH_MAP);
        }

        $value = mb_strtolower($value, 'UTF-8');

        // Strip combining diacritical marks (Arabic tashkeel / harakat) in normalized form.
        $withoutMarks = preg_replace('/\p{Mn}+/u', '', $value);
        $value = is_string($withoutMarks) ? $withoutMarks : $value;

        // Replace non-letter / non-digit separators with single hyphens.
        $hyphenated = preg_replace('/[^\p{L}\p{N}]+/u', '-', $value);
        $normalized = trim(is_string($hyphenated) ? $hyphenated : '', '-');

        if ($normalized === '' || $normalized === '.' || $normalized === '..') {
            throw new InvalidSlugException('Slug cannot be empty after normalization.');
        }

        return $normalized;
    }

    public function formatDisplaySlug(string $raw, string $locale = 'en', bool $transliterateTurkish = true): string
    {
        return $this->normalize($raw, $locale, $transliterateTurkish);
    }

    /**
     * @param  array<int, string>  $extraReserved
     */
    public function isReserved(string $normalizedSlug, array $extraReserved = []): bool
    {
        $needle = mb_strtolower($normalizedSlug, 'UTF-8');

        if (in_array($needle, self::RESERVED_SLUGS, true)) {
            return true;
        }

        foreach ($extraReserved as $seg) {
            if ($needle === mb_strtolower($seg, 'UTF-8')) {
                return true;
            }
        }

        return false;
    }
}
