<?php

declare(strict_types=1);

namespace App\Services\Search;

use InvalidArgumentException;

final class SearchPath
{
    public const MAX_URL_BYTES = 2048;

    public const MAX_PER_PAGE = 50;

    /**
     * Canonical 24-key order (§9.2 / docs/contracts/search-path-grammar.md).
     *
     * @var list<string>
     */
    public const CANONICAL_KEYS = [
        'type',
        'grade',
        'source',
        'author',
        'muhaddith',
        'narrator',
        'companion',
        'grader',
        'hadith_type',
        'discipline',
        'topic',
        'surah',
        'verse',
        'lang',
        'meal',
        'translator',
        'isnad',
        'tafsir',
        'sharh',
        'warning',
        'mode',
        'sort',
        'page',
        'limit',
    ];

    /**
     * In-memory static cache of lang/search/{locale}.json (loaded once per worker, 0 SQL).
     *
     * @var array<string, array{root: string, local_to_canonical: array<string, string>, canonical_to_local: array<string, string>}>
     */
    private static array $localeCache = [];

    private string $langDir;

    public function __construct(?string $langDir = null)
    {
        $this->langDir = $langDir ?? dirname(__DIR__, 3).'/lang/search';
    }

    /**
     * @return array{root: string, local_to_canonical: array<string, string>, canonical_to_local: array<string, string>}
     */
    private function loadLocaleDictionary(string $locale): array
    {
        $code = preg_replace('/[^a-z0-9_-]/', '', strtolower($locale)) ?: 'en';
        if (isset(self::$localeCache[$code])) {
            return self::$localeCache[$code];
        }

        $file = $this->langDir.'/'.$code.'.json';
        if (! is_file($file)) {
            $code = 'en';
            if (isset(self::$localeCache[$code])) {
                return self::$localeCache[$code];
            }
            $file = $this->langDir.'/en.json';
        }

        $raw = file_get_contents($file);
        if ($raw === false) {
            throw new InvalidArgumentException("Unable to load search locale file [{$file}].");
        }

        /** @var array{root?: string, segments?: array<string, string>} $decoded */
        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        $segments = is_array($decoded['segments'] ?? null) ? $decoded['segments'] : [];
        $root = is_string($decoded['root'] ?? null) && $decoded['root'] !== '' ? $decoded['root'] : 'search';

        $entry = [
            'root' => $root,
            'local_to_canonical' => $segments,
            'canonical_to_local' => array_flip($segments),
        ];

        self::$localeCache[$code] = $entry;

        return $entry;
    }

    public function parse(string $locale, ?string $tail): SearchQuery
    {
        $locale = strtolower(trim($locale));
        $tail = $tail !== null ? trim($tail, '/') : '';

        if (strlen($tail) > self::MAX_URL_BYTES) {
            throw new InvalidArgumentException('Search URL exceeds maximum allowed byte length.');
        }

        if ($tail === '') {
            return new SearchQuery(locale: $locale);
        }

        // Reject double-encoding (%252F), null bytes, control chars, or dot traversal (§9.2).
        if (preg_match('/%25[0-9a-f]{2}/i', $tail) === 1 || preg_match('/[\x00-\x1F\x7F]/', $tail) === 1) {
            throw new InvalidArgumentException('Unsafe characters or double encoding in search path.');
        }

        $segments = explode('/', $tail);
        foreach ($segments as $seg) {
            if ($seg === '' || $seg === '.' || $seg === '..') {
                throw new InvalidArgumentException('Invalid path segment in search path.');
            }
        }

        $dict = $this->loadLocaleDictionary($locale);
        $keyMap = $dict['local_to_canonical'];
        $term = '';
        $idx = 0;

        // First segment is the search term if it is NOT a known filter key.
        $firstDecoded = rawurldecode($segments[0]);
        if (! isset($keyMap[$firstDecoded])) {
            $term = $this->decodeTerm($firstDecoded);
            $idx = 1;
        }

        $filters = [];
        $mode = 'default';
        $sort = 'relevance';
        $page = 1;
        $perPage = 20;

        $count = count($segments);
        while ($idx < $count) {
            $rawKey = rawurldecode($segments[$idx]);
            if (! isset($keyMap[$rawKey])) {
                throw new InvalidArgumentException("Unknown search filter key [{$rawKey}].");
            }
            if ($idx + 1 >= $count) {
                throw new InvalidArgumentException("Missing value for search filter key [{$rawKey}].");
            }

            $canonicalKey = $keyMap[$rawKey];
            $rawVal = rawurldecode($segments[$idx + 1]);
            $idx += 2;

            if ($canonicalKey === 'mode') {
                if (! in_array($rawVal, ['default', 'exact', 'fuzzy'], true)) {
                    throw new InvalidArgumentException("Invalid search mode [{$rawVal}].");
                }
                $mode = $rawVal;
            } elseif ($canonicalKey === 'sort') {
                if (! in_array($rawVal, ['relevance', 'popularity', 'recent'], true)) {
                    throw new InvalidArgumentException("Invalid sort option [{$rawVal}].");
                }
                $sort = $rawVal;
            } elseif ($canonicalKey === 'page') {
                if (! ctype_digit($rawVal) || (int) $rawVal < 1) {
                    throw new InvalidArgumentException("Invalid page number [{$rawVal}].");
                }
                $page = (int) $rawVal;
            } elseif ($canonicalKey === 'limit') {
                if (! ctype_digit($rawVal) || (int) $rawVal < 1 || (int) $rawVal > self::MAX_PER_PAGE) {
                    throw new InvalidArgumentException("Invalid limit [{$rawVal}] (max ".self::MAX_PER_PAGE.').');
                }
                $perPage = (int) $rawVal;
            } else {
                $parts = array_values(array_unique(array_filter(array_map('trim', explode(',', $rawVal)), static fn (string $v): bool => $v !== '')));
                sort($parts);
                if ($parts === []) {
                    throw new InvalidArgumentException("Empty value for filter [{$rawKey}].");
                }
                $filters[$canonicalKey] = $parts;
            }
        }

        return new SearchQuery(
            locale: $locale,
            term: $term,
            filters: $filters,
            mode: $mode,
            sort: $sort,
            page: $page,
            perPage: $perPage,
        );
    }

    public function build(SearchQuery $query): string
    {
        $locale = strtolower($query->locale);
        $dict = $this->loadLocaleDictionary($locale);
        $root = $dict['root'];
        $canonicalToLocal = $dict['canonical_to_local'];

        $parts = ['', $locale, $root];

        if ($query->term !== '') {
            $parts[] = $this->encodeTerm($query->term);
        }

        foreach (self::CANONICAL_KEYS as $cKey) {
            $localKey = $canonicalToLocal[$cKey] ?? $cKey;

            if ($cKey === 'mode') {
                if ($query->mode !== 'default') {
                    $parts[] = $localKey;
                    $parts[] = $query->mode;
                }
            } elseif ($cKey === 'sort') {
                if ($query->sort !== 'relevance') {
                    $parts[] = $localKey;
                    $parts[] = $query->sort;
                }
            } elseif ($cKey === 'page') {
                if ($query->page > 1) {
                    $parts[] = $localKey;
                    $parts[] = (string) $query->page;
                }
            } elseif ($cKey === 'limit') {
                if ($query->perPage !== 20) {
                    $parts[] = $localKey;
                    $parts[] = (string) $query->perPage;
                }
            } elseif (isset($query->filters[$cKey]) && $query->filters[$cKey] !== []) {
                $vals = array_values(array_unique($query->filters[$cKey]));
                sort($vals);
                $parts[] = $localKey;
                $parts[] = implode(',', array_map('rawurlencode', $vals));
            }
        }

        return implode('/', $parts);
    }

    public function encodeTerm(string $term): string
    {
        // Terms containing '/' or starting with '~' use '~' + base64url (§9.2).
        if (str_contains($term, '/') || str_starts_with($term, '~')) {
            $b64 = rtrim(strtr(base64_encode($term), '+/', '-_'), '=');

            return '~'.$b64;
        }

        return rawurlencode($term);
    }

    public function decodeTerm(string $segment): string
    {
        if (str_starts_with($segment, '~')) {
            $encoded = substr($segment, 1);
            $padded = strtr($encoded, '-_', '+/').str_repeat('=', (4 - strlen($encoded) % 4) % 4);
            $decoded = base64_decode($padded, true);
            if ($decoded === false) {
                throw new InvalidArgumentException('Malformed base64url search term.');
            }

            return $decoded;
        }

        return $segment;
    }
}
