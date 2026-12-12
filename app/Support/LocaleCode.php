<?php

declare(strict_types=1);

namespace App\Support;

use InvalidArgumentException;

final class LocaleCode
{
    private const BCP47_PATTERN = '/^[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-(?:[A-Z]{2}|[0-9]{3}))?(?:-[a-zA-Z0-9]{5,8})*$/';

    public static function normalize(string $raw): string
    {
        $trimmed = str_replace('_', '-', trim($raw));
        if ($trimmed === '') {
            throw new InvalidArgumentException('Locale code cannot be empty.');
        }

        $parts = explode('-', $trimmed);
        $normalized = [];

        foreach ($parts as $index => $part) {
            if ($index === 0) {
                $normalized[] = strtolower($part);
            } elseif (strlen($part) === 4 && ctype_alpha($part)) {
                $normalized[] = ucfirst(strtolower($part));
            } elseif (strlen($part) === 2 && ctype_alpha($part)) {
                $normalized[] = strtoupper($part);
            } else {
                $normalized[] = $part;
            }
        }

        $candidate = implode('-', $normalized);

        if (strlen($candidate) > 32 || preg_match(self::BCP47_PATTERN, $candidate) !== 1) {
            throw new InvalidArgumentException("Invalid BCP 47 locale code: {$raw}");
        }

        return $candidate;
    }

    public static function isValid(string $raw): bool
    {
        try {
            self::normalize($raw);

            return true;
        } catch (InvalidArgumentException) {
            return false;
        }
    }
}
