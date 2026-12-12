<?php

declare(strict_types=1);

namespace Tests\Fixtures;

abstract class FixtureFactory
{
    private static int $sequence = 0;

    public static function nextSequence(): int
    {
        return ++self::$sequence;
    }

    public static function uniqueSlug(string $prefix = 'fixture'): string
    {
        return sprintf('%s-%d-%s', $prefix, self::nextSequence(), bin2hex(random_bytes(3)));
    }

    /**
     * Controlled multilingual sample texts (Arabic, Turkish, Latin transliteration) for integration fixtures.
     *
     * @return array{ar: string, tr: string, la: string}
     */
    public static function sampleMultilingualVerse(): array
    {
        return [
            'ar' => 'بِسْمِ اللَّهِ الرَّحْمَٰنِ الرَّحِيمِ',
            'tr' => 'Rahmân ve Rahîm olan Allah’ın adıyla.',
            'la' => 'Bismillâhirrahmânirrahîm',
        ];
    }
}
