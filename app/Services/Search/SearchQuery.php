<?php

declare(strict_types=1);

namespace App\Services\Search;

final readonly class SearchQuery
{
    /**
     * @param  array<string, list<string>>  $filters  Sorted, deduplicated canonical filter map keyed by canonical key.
     */
    public function __construct(
        public string $locale,
        public string $term = '',
        public array $filters = [],
        public string $mode = 'default',
        public string $sort = 'relevance',
        public int $page = 1,
        public int $perPage = 20,
    ) {}

    /**
     * Order-independent canonical SHA-256 Redis cache key (§6.2, TASK-0503).
     */
    public function cacheKey(int $indexGeneration): string
    {
        $normalizedFilters = $this->filters;
        ksort($normalizedFilters);
        foreach ($normalizedFilters as $k => $vals) {
            $u = array_values(array_unique($vals));
            sort($u);
            $normalizedFilters[$k] = $u;
        }

        $canonical = [
            'locale' => strtolower($this->locale),
            'term' => $this->term,
            'filters' => $normalizedFilters,
            'mode' => $this->mode,
            'sort' => $this->sort,
            'page' => $this->page,
            'per_page' => $this->perPage,
        ];

        $hash = hash('sha256', json_encode($canonical, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return "eh:search:{$indexGeneration}:".strtolower($this->locale).":{$hash}";
    }
}
