<?php

declare(strict_types=1);

namespace App\Support;

use Normalizer;

final class NameNormalizer
{
    public static function normalize(string $raw): string
    {
        $collapsed = preg_replace('/\s+/u', ' ', trim($raw)) ?? trim($raw);
        if ($collapsed === '') {
            return '';
        }

        if (class_exists(Normalizer::class)) {
            $decomposed = Normalizer::normalize($collapsed, Normalizer::FORM_KD);
            if (is_string($decomposed)) {
                $collapsed = $decomposed;
            }
        }

        // Remove Unicode combining marks (Arabic tashkeel + Latin diacritics) and Arabic tatweel.
        $stripped = preg_replace('/[\p{Mn}\x{0640}]/u', '', $collapsed) ?? $collapsed;
        $folded = str_replace(['أ', 'إ', 'آ', 'ٱ', 'ى'], ['ا', 'ا', 'ا', 'ا', 'ي'], $stripped);

        return mb_strtolower($folded, 'UTF-8');
    }
}
