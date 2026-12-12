<?php

declare(strict_types=1);

namespace App\Services\ReadModel;

use InvalidArgumentException;

final class CacheKey
{
    public static function prefix(): string
    {
        $configured = config('read_models.key_prefix', 'eh');

        return is_string($configured) && $configured !== '' ? rtrim($configured, ':') : 'eh';
    }

    public static function entityTag(string $type, int|string $id): string
    {
        return sprintf('{%s:%s}', self::segment($type), self::segment((string) $id));
    }

    public static function normalizeInput(string $raw): string
    {
        $trimmed = trim($raw);
        $lower = mb_strtolower($trimmed, 'UTF-8');

        return (string) preg_replace('/\s+/u', ' ', $lower);
    }

    public static function hashInput(string $raw): string
    {
        return hash('sha256', self::normalizeInput($raw));
    }

    /**
     * @param  array<array-key, mixed>  $params
     */
    public static function canonicalQueryHash(array $params): string
    {
        $normalized = self::normalizeArray($params);
        $encoded = json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return hash('sha256', is_string($encoded) ? $encoded : '');
    }

    public static function hadith(int $id, string $locale, int $revision): string
    {
        return sprintf(
            '%s:rm:v1:%s:%s:%d',
            self::prefix(),
            self::entityTag('hadith', $id),
            self::segment($locale),
            $revision
        );
    }

    public static function graph(int $id, int $revision, string $view = 'default'): string
    {
        return sprintf(
            '%s:rm:v1:graph:%s:%d:%s',
            self::prefix(),
            self::entityTag('graph', $id),
            $revision,
            self::segment($view)
        );
    }

    public static function quranSurah(int $surahId, string $textVersion, int $revision): string
    {
        return sprintf(
            '%s:rm:v1:quran:surah:%s:%s:%d',
            self::prefix(),
            self::entityTag('surah', $surahId),
            self::segment($textVersion),
            $revision
        );
    }

    public static function quranMeal(int $surahId, int $editionId, string $textVersion, int $revision): string
    {
        return sprintf(
            '%s:rm:v1:quran:meal:%s:%d:%s:%d',
            self::prefix(),
            self::entityTag('surah', $surahId),
            $editionId,
            self::segment($textVersion),
            $revision
        );
    }

    public static function quranComparisonEdition(int $surahId, string $textVersion, int $editionId, int $revision): string
    {
        return sprintf(
            '%s:rm:v1:quran:surah:%s:text:%s:edition:%d:rev:%d',
            self::prefix(),
            self::entityTag('surah', $surahId),
            self::segment($textVersion),
            $editionId,
            $revision
        );
    }

    public static function dictQuran(string $locale, int $revision): string
    {
        return sprintf(
            '%s:dict:quran:%s:%d',
            self::prefix(),
            self::entityTag('dict_quran', $locale),
            $revision
        );
    }

    public static function dictQuranMetadata(string $scheme, string $layout, int $revision): string
    {
        return sprintf(
            '%s:dict:quran:metadata:%s:%s:%d',
            self::prefix(),
            self::entityTag('dict_quran_meta', $scheme),
            self::segment($layout),
            $revision
        );
    }

    public static function quranVerseRelations(int $verseId, int $revision): string
    {
        return sprintf(
            '%s:rm:v1:quran:verse:%s:relations:%d',
            self::prefix(),
            self::entityTag('verse', $verseId),
            $revision
        );
    }

    public static function hadithRelations(int $hadithId, int $revision): string
    {
        return sprintf(
            '%s:rm:v1:hadith:%s:relations:%d',
            self::prefix(),
            self::entityTag('hadith', $hadithId),
            $revision
        );
    }

    public static function quranSurahRelatedHadiths(int $surahId, int $revision): string
    {
        return sprintf(
            '%s:rm:v1:quran:surah:%s:related-hadiths:%d',
            self::prefix(),
            self::entityTag('surah', $surahId),
            $revision
        );
    }

    public static function person(int $id, string $locale, int $revision): string
    {
        return sprintf(
            '%s:rm:v1:%s:%s:%d',
            self::prefix(),
            self::entityTag('person', $id),
            self::segment($locale),
            $revision
        );
    }

    public static function work(int $id, string $locale, int $revision): string
    {
        return sprintf(
            '%s:rm:v1:%s:%s:%d',
            self::prefix(),
            self::entityTag('work', $id),
            self::segment($locale),
            $revision
        );
    }

    public static function topic(int $id, string $locale, int $revision): string
    {
        return sprintf(
            '%s:rm:v1:%s:%s:%d',
            self::prefix(),
            self::entityTag('topic', $id),
            self::segment($locale),
            $revision
        );
    }

    public static function slug(string $locale, string $type, string $rawSlug): string
    {
        return sprintf(
            '%s:slug:v1:%s:%s:{%s}',
            self::prefix(),
            self::segment($locale),
            self::segment($type),
            self::hashInput($rawSlug)
        );
    }

    public static function slugNegative(string $locale, string $type, string $rawSlug): string
    {
        return sprintf(
            '%s:slug:v1:%s:%s:{%s}:neg',
            self::prefix(),
            self::segment($locale),
            self::segment($type),
            self::hashInput($rawSlug)
        );
    }

    public static function urls(string $type, int $id, int $revision): string
    {
        return sprintf(
            '%s:urls:v1:%s:%d',
            self::prefix(),
            self::entityTag($type, $id),
            $revision
        );
    }

    public static function dict(string $generation, string $locale): string
    {
        return sprintf(
            '%s:dict:%s:%s',
            self::prefix(),
            self::entityTag('dict', $generation),
            self::segment($locale)
        );
    }

    /**
     * @param  array<array-key, mixed>|string  $queryOrHash
     */
    public static function search(string $indexGeneration, string $locale, array|string $queryOrHash): string
    {
        $hash = is_array($queryOrHash)
            ? self::canonicalQueryHash($queryOrHash)
            : (preg_match('/^[a-f0-9]{64}$/', $queryOrHash) === 1 ? $queryOrHash : self::hashInput($queryOrHash));

        return sprintf(
            '%s:search:%s:%s:%s',
            self::prefix(),
            self::segment($indexGeneration),
            self::segment($locale),
            $hash
        );
    }

    public static function head(string $type, int|string $id, string $locale = 'global', string $kind = 'detail'): string
    {
        return sprintf(
            '%s:head:%s:%s:%s',
            self::prefix(),
            self::entityTag($type, $id),
            self::segment($locale),
            self::segment($kind)
        );
    }

    public static function headCache(string $type, int|string $id, string $locale = 'global', string $kind = 'detail'): string
    {
        return sprintf(
            '%s:head_cache:%s:%s:%s',
            self::prefix(),
            self::entityTag($type, $id),
            self::segment($locale),
            self::segment($kind)
        );
    }

    public static function negative(string $type, int|string $id, string $locale = 'global', string $kind = 'detail'): string
    {
        return sprintf(
            '%s:neg:%s:%s:%s',
            self::prefix(),
            self::entityTag($type, $id),
            self::segment($locale),
            self::segment($kind)
        );
    }

    public static function payload(string $type, int|string $id, string $locale, string $kind, int $revision): string
    {
        return match ($kind) {
            'hadith', 'detail' => match ($type) {
                'hadith' => self::hadith((int) $id, $locale, $revision),
                'person' => self::person((int) $id, $locale, $revision),
                'work' => self::work((int) $id, $locale, $revision),
                'topic' => self::topic((int) $id, $locale, $revision),
                default => self::generic($type, $id, $locale, $kind, $revision),
            },
            'urls' => self::urls($type, (int) $id, $revision),
            'relations' => match ($type) {
                'verse', 'quran_verse' => self::quranVerseRelations((int) $id, $revision),
                'hadith' => self::hadithRelations((int) $id, $revision),
                default => self::generic($type, $id, $locale, $kind, $revision),
            },
            'related-hadiths' => $type === 'surah'
                ? self::quranSurahRelatedHadiths((int) $id, $revision)
                : self::generic($type, $id, $locale, $kind, $revision),
            default => self::generic($type, $id, $locale, $kind, $revision),
        };
    }

    public static function generic(string $type, int|string $id, string $locale, string $kind, int $revision): string
    {
        return sprintf(
            '%s:rm:v1:%s:%s:%s:%d',
            self::prefix(),
            self::entityTag($type, $id),
            self::segment($locale),
            self::segment($kind),
            $revision
        );
    }

    public static function quranAudio(int $surahId, int $recitationId, int $revision): string
    {
        return sprintf(
            '%s:rm:v1:quran:audio:%s:%d:%d',
            self::prefix(),
            self::entityTag('surah', $surahId),
            $recitationId,
            $revision
        );
    }

    public static function prayer(string $provider, int|string $locationId, string $method, string $date, int $revision): string
    {
        return sprintf(
            '%s:prayer:%s:%s:%s:%s:%d',
            self::prefix(),
            self::segment($provider),
            self::entityTag('prayer_loc', (string) $locationId),
            self::segment($method),
            self::segment($date),
            $revision
        );
    }

    public static function lock(string $targetKey): string
    {
        return sprintf('%s:lock:%s', self::prefix(), hash('sha256', $targetKey));
    }

    public static function circuitBreaker(string $connection): string
    {
        return sprintf('%s:cb:%s', self::prefix(), self::segment($connection));
    }

    private static function segment(string $value): string
    {
        $clean = trim($value);
        if ($clean === '') {
            throw new InvalidArgumentException('Cache key segment cannot be empty.');
        }

        if (preg_match('/^[a-zA-Z0-9._-]+$/', $clean) === 1) {
            return strtolower($clean);
        }

        return hash('sha256', self::normalizeInput($clean));
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    private static function normalizeArray(array $values): array
    {
        if (array_is_list($values)) {
            return array_map(
                static fn (mixed $v): mixed => is_array($v) ? self::normalizeArray($v) : $v,
                $values
            );
        }

        ksort($values);

        foreach ($values as $k => $v) {
            if (is_array($v)) {
                $values[$k] = self::normalizeArray($v);
            } elseif (is_string($v)) {
                $values[$k] = self::normalizeInput($v);
            }
        }

        return $values;
    }
}
