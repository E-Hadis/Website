<?php

declare(strict_types=1);

namespace App\Services\Quran;

final class ArabicTextNormalizer
{
    /**
     * Produce a normalized Arabic search string WITHOUT ever mutating the original exact_text (§4.5, §5).
     */
    public function normalizeForSearch(string $exactText): string
    {
        // 1. Remove tatwil / kashida (U+0640) and Arabic diacritics / Quranic annotation marks.
        $cleaned = preg_replace('/[\x{0640}\x{0610}-\x{061A}\x{064B}-\x{065F}\x{0670}\x{06D6}-\x{06ED}]/u', '', $exactText) ?? $exactText;

        // 2. Unify Alef variants, Alef Maksura, and Hamza carriers for search recall.
        $cleaned = str_replace(
            ['أ', 'إ', 'آ', 'ٱ', 'ى', 'ة', 'ؤ', 'ئ'],
            ['ا', 'ا', 'ا', 'ا', 'ي', 'ه', 'و', 'ي'],
            $cleaned
        );

        // 3. Collapse whitespace.
        $cleaned = preg_replace('/\s+/u', ' ', trim($cleaned)) ?? trim($cleaned);

        return $cleaned;
    }

    public function checksum(string $exactText): string
    {
        return hash('sha256', $exactText);
    }
}
