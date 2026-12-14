<?php

declare(strict_types=1);

namespace App\Services\Search;

use App\Services\Quran\ArabicTextNormalizer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Throwable;

final class SearchService
{
    /**
     * Allowlisted canonical filter key -> Typesense field mapping (prevents raw filter_by injection — §7.2).
     *
     * @var array<string, string>
     */
    private const FILTER_FIELD_MAP = [
        'type' => 'entity_type',
        'grade' => 'grade_codes',
        'hadith_type' => 'classification_codes',
        'source' => 'work_ids',
        'author' => 'author_ids',
        'narrator' => 'narrator_ids',
        'companion' => 'companion_ids',
        'topic' => 'topic_ids',
        'surah' => 'surah_number',
        'meal' => 'edition_ids',
        'lang' => 'content_locales',
        'isnad' => 'has_isnad',
    ];

    /** @var list<string> */
    private const DISJUNCTIVE_FACET_KEYS = ['type', 'grade', 'meal', 'topic', 'author', 'narrator'];

    public function __construct(
        private readonly TypesenseClient $client,
        private readonly HighlightSanitizer $sanitizer = new HighlightSanitizer,
        private readonly ArabicTextNormalizer $arNormalizer = new ArabicTextNormalizer,
    ) {}

    /**
     * Execute high-speed search:
     * 1) Warm Redis cache hit -> 0 SQL, 0 Typesense (single Redis GET).
     * 2) Cache miss -> single-round-trip Typesense /multi_search (main hits + disjunctive self-excluded facets).
     * 3) Typesense outage -> throws SearchUnavailableException (HTTP 503 Retry-After); NEVER falls back to PG LIKE/FTS!
     *
     * @return array{
     *     cache_hit: bool,
     *     index_generation: int,
     *     found: int,
     *     page: int,
     *     per_page: int,
     *     hits: list<array<string, mixed>>,
     *     facets: array<string, list<array{value: string, count: int}>>
     * }
     */
    public function search(SearchQuery $query, string $family = 'library_search', ?int $generationOverride = null): array
    {
        $generation = $generationOverride ?? $this->resolveActiveGeneration($family, $query->locale);
        $cacheKey = $query->cacheKey($generation);

        // 1. Warm Redis L1 search cache (0 SQL, 0 Typesense).
        try {
            $cachedJson = Redis::connection('cache')->command('get', [$cacheKey]);
            if (is_string($cachedJson) && $cachedJson !== '') {
                /** @var array<string, mixed> $decoded */
                $decoded = json_decode($cachedJson, true, 512, JSON_THROW_ON_ERROR);
                $decoded['cache_hit'] = true;

                /** @var array{cache_hit: bool, index_generation: int, found: int, page: int, per_page: int, hits: list<array<string, mixed>>, facets: array<string, list<array{value: string, count: int}>>} $decoded */
                return $decoded;
            }
        } catch (Throwable) {
            // Redis cache error does not block Typesense search.
        }

        // 2. Build single-round-trip Typesense multi_search payload (main query + disjunctive self-excluded facets).
        $alias = $family.'_'.strtolower($query->locale);
        $qString = $this->normalizeQueryTerm($query->term, $query->locale);
        $isExact = $query->mode === 'exact' || $this->looksLikeExactReference($query->term);

        $baseParams = [
            'collection' => $alias,
            'q' => $qString !== '' ? $qString : '*',
            'query_by' => 'exact_number,title,body,normalized_body',
            'query_by_weights' => '12,6,3,2',
            // Strict precision & anti-noise scoring:
            // - Never drop query tokens (prevents unrelated single-word fallback noise).
            // - Never allow typos on numbers or short Arabic/Turkish roots (<5 chars).
            // - Prefix match only on exact_number & title (never body) to avoid substring noise.
            'prefix' => $isExact ? 'false,false,false,false' : 'true,true,false,false',
            'num_typos' => $isExact ? '0,0,0,0' : '0,1,1,1',
            'min_len_1typo' => 5,
            'min_len_2typo' => 9,
            'typo_tokens_threshold' => 1,
            'drop_tokens_threshold' => 0,
            'enable_typos_for_numerical_tokens' => false,
            'prioritize_exact_match' => true,
            'prioritize_token_position' => true,
            'prioritize_num_matching_fields' => true,
            'text_match_type' => 'max_weight',
            'highlight_start_tag' => '<mark>',
            'highlight_end_tag' => '</mark>',
        ];

        $mainSearch = $baseParams + [
            'page' => $query->page,
            'per_page' => $query->perPage,
            'facet_by' => implode(',', array_map(static fn (string $k): string => self::FILTER_FIELD_MAP[$k], self::DISJUNCTIVE_FACET_KEYS)),
            'max_facet_values' => 30,
        ];

        $mainFilter = $this->buildFilterBy($query->filters);
        if ($mainFilter !== '') {
            $mainSearch['filter_by'] = $mainFilter;
        }

        if ($query->sort === 'popularity') {
            $mainSearch['sort_by'] = 'popularity_score:desc,_text_match:desc';
        } elseif ($query->sort === 'recent') {
            $mainSearch['sort_by'] = 'updated_at_ts:desc,_text_match:desc';
        } else {
            // Strict relevance-first ordering; popularity only breaks exact score ties.
            $mainSearch['sort_by'] = '_text_match:desc,popularity_score:desc';
        }

        $searches = [$mainSearch];
        /** @var list<string> $disjunctiveIndexMap */
        $disjunctiveIndexMap = [];

        foreach (self::DISJUNCTIVE_FACET_KEYS as $facetKey) {
            if (! isset($query->filters[$facetKey]) || $query->filters[$facetKey] === []) {
                continue;
            }
            // Self-excluded filter: include all OTHER active filters so user sees sibling counts (§7.2).
            $otherFilters = $query->filters;
            unset($otherFilters[$facetKey]);

            $facetSearch = $baseParams + [
                'per_page' => 0,
                'facet_by' => self::FILTER_FIELD_MAP[$facetKey],
                'max_facet_values' => 30,
            ];
            $otherFilterStr = $this->buildFilterBy($otherFilters);
            if ($otherFilterStr !== '') {
                $facetSearch['filter_by'] = $otherFilterStr;
            }
            $searches[] = $facetSearch;
            $disjunctiveIndexMap[] = $facetKey;
        }

        try {
            $rawResponse = $this->client->multiSearch($searches);
        } catch (Throwable $e) {
            throw new SearchUnavailableException('Typesense search unavailable: '.$e->getMessage(), 503, $e);
        }

        /** @var list<array<string, mixed>> $results */
        $results = is_array($rawResponse['results'] ?? null) ? $rawResponse['results'] : [];
        $mainRes = $results[0] ?? [];

        $hits = [];
        foreach (is_array($mainRes['hits'] ?? null) ? $mainRes['hits'] : [] as $hit) {
            if (! is_array($hit)) {
                continue;
            }
            $doc = is_array($hit['document'] ?? null) ? $hit['document'] : [];
            $snippet = '';
            if (is_array($hit['highlight'] ?? null)) {
                foreach (['body', 'title', 'normalized_body'] as $f) {
                    if (isset($hit['highlight'][$f]['snippet']) && is_string($hit['highlight'][$f]['snippet'])) {
                        $snippet = $this->sanitizer->sanitize($hit['highlight'][$f]['snippet']);
                        break;
                    }
                }
            }
            $hits[] = [
                'id' => (string) ($doc['id'] ?? ''),
                'entity_type' => (string) ($doc['entity_type'] ?? ''),
                'entity_id' => (int) ($doc['entity_id'] ?? 0),
                'public_id' => (string) ($doc['public_id'] ?? ''),
                'title' => (string) ($doc['title'] ?? ''),
                'snippet' => $snippet,
                'score' => (int) ($hit['text_match'] ?? 0),
                'grade_codes' => is_array($doc['grade_codes'] ?? null) ? $doc['grade_codes'] : [],
                'edition_ids' => is_array($doc['edition_ids'] ?? null) ? $doc['edition_ids'] : [],
            ];
        }

        // Merge main facet counts + disjunctive self-excluded facet overrides.
        $facets = $this->extractFacets($mainRes);
        foreach ($disjunctiveIndexMap as $offset => $facetKey) {
            $subRes = $results[$offset + 1] ?? [];
            $subFacets = $this->extractFacets($subRes);
            if (isset($subFacets[$facetKey])) {
                $facets[$facetKey] = $subFacets[$facetKey];
            }
        }

        $payload = [
            'cache_hit' => false,
            'index_generation' => $generation,
            'found' => (int) ($mainRes['found'] ?? 0),
            'page' => $query->page,
            'per_page' => $query->perPage,
            'hits' => $hits,
            'facets' => $facets,
        ];

        // Store in Redis L1 cache with 5-15 min TTL + jitter (§6.2).
        try {
            $ttl = random_int(300, 900);
            Redis::connection('cache')->command('setex', [
                $cacheKey,
                $ttl,
                json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            ]);
        } catch (Throwable) {
            // Ignore cache write errors.
        }

        return $payload;
    }

    /**
     * Resolve active generation from Redis state cache first (0 SQL on warm path!).
     */
    public function resolveActiveGeneration(string $family, string $locale): int
    {
        $genKey = "eh:search:gen:{$family}:".strtolower($locale);
        try {
            $cached = Redis::connection('state')->command('get', [$genKey]);
            if (is_numeric($cached) && (int) $cached >= 1) {
                return (int) $cached;
            }
        } catch (Throwable) {
            // Fall through to DB lookup.
        }

        $gen = (int) (DB::connection('pgsql_direct')
            ->table('search_index_state')
            ->where('index_family', $family)
            ->where('locale_code', strtolower($locale))
            ->where('status', 'active')
            ->value('generation') ?? 1);

        try {
            Redis::connection('state')->command('setex', [$genKey, 60, (string) $gen]);
        } catch (Throwable) {
            // Ignore.
        }

        return $gen;
    }

    /**
     * @param  array<string, list<string>>  $filters
     */
    private function buildFilterBy(array $filters): string
    {
        $clauses = [];
        foreach ($filters as $key => $values) {
            $field = self::FILTER_FIELD_MAP[$key] ?? null;
            if ($field === null || $values === []) {
                continue;
            }
            if ($field === 'surah_number') {
                $ints = array_filter($values, static fn (string $v): bool => ctype_digit($v));
                if ($ints !== []) {
                    $clauses[] = $field.':=['.implode(',', $ints).']';
                }
            } elseif ($field === 'has_isnad') {
                $bool = strtolower($values[0]) === 'true' || $values[0] === '1' ? 'true' : 'false';
                $clauses[] = $field.':='.$bool;
            } else {
                // Backtick-escape each value to prevent Typesense filter_by syntax injection.
                $escaped = array_map(
                    static fn (string $v): string => '`'.str_replace('`', '', $v).'`',
                    $values
                );
                $clauses[] = $field.':=['.implode(',', $escaped).']';
            }
        }

        return implode(' && ', $clauses);
    }

    private function normalizeQueryTerm(string $term, string $locale): string
    {
        $trimmed = trim($term);
        if ($trimmed === '') {
            return '';
        }
        if (strtolower($locale) === 'ar') {
            return $this->arNormalizer->normalizeForSearch($trimmed);
        }

        return $trimmed;
    }

    private function looksLikeExactReference(string $term): bool
    {
        return preg_match('/^(EHD-\d+|\d{1,3}:\d{1,3})$/i', trim($term)) === 1;
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<string, list<array{value: string, count: int}>>
     */
    private function extractFacets(array $result): array
    {
        $fieldToKey = array_flip(self::FILTER_FIELD_MAP);
        $out = [];
        foreach (is_array($result['facet_counts'] ?? null) ? $result['facet_counts'] : [] as $fc) {
            if (! is_array($fc)) {
                continue;
            }
            $fieldName = (string) ($fc['field_name'] ?? '');
            $canonicalKey = $fieldToKey[$fieldName] ?? $fieldName;
            $counts = [];
            foreach (is_array($fc['counts'] ?? null) ? $fc['counts'] : [] as $c) {
                if (is_array($c)) {
                    $counts[] = [
                        'value' => (string) ($c['value'] ?? ''),
                        'count' => (int) ($c['count'] ?? 0),
                    ];
                }
            }
            $out[$canonicalKey] = $counts;
        }

        return $out;
    }
}
