<?php

declare(strict_types=1);

namespace App\Services\Documentation;

use App\Services\Search\SearchReindexService;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * Runtime zero-SQL, zero-markdown-parse documentation reader backed by pre-built allowlist manifest (TASK-0508).
 */
final class DocumentationService
{
    /** @var array<string, mixed>|null */
    private static ?array $memoryManifest = null;

    public function __construct(
        private readonly SearchReindexService $reindexService,
    ) {}

    public static function flushMemoryCache(): void
    {
        self::$memoryManifest = null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getPage(string $locale, string $slug = 'index'): ?array
    {
        $locale = strtolower(trim($locale));
        $slug = trim($slug, '/');
        if ($slug === '') {
            $slug = 'index';
        }

        // Reject traversal or control characters before allowlist lookup.
        if (str_contains($slug, '..') || preg_match('/[\x00-\x1F\x7F]/', $slug) === 1) {
            return null;
        }

        $manifest = $this->loadManifest();
        $page = $manifest['pages'][$locale][$slug] ?? null;
        if (! is_array($page)) {
            return null;
        }

        $id = (string) ($page['id'] ?? '');
        $page['hreflang'] = is_array($manifest['hreflang_by_id'][$id] ?? null)
            ? $manifest['hreflang_by_id'][$id]
            : [$locale => $slug];
        $page['navigation'] = $manifest['navigation'][$locale] ?? [];
        $page['build_hash'] = $manifest['build_hash'] ?? '';

        return $page;
    }

    /**
     * Index published documentation pages for a locale into Typesense `docs_search_{locale}`.
     *
     * @return array{family: string, locale: string, generation: int, collection: string, alias: string, doc_count: int, watermark: int}
     */
    public function indexLocaleToTypesense(string $locale): array
    {
        $locale = strtolower(trim($locale));
        $manifest = $this->loadManifest();
        $pages = is_array($manifest['pages'][$locale] ?? null) ? $manifest['pages'][$locale] : [];

        $docs = [];
        $seq = 1;
        foreach ($pages as $slug => $page) {
            if (! is_array($page)) {
                continue;
            }
            $docs[] = [
                'id' => 'doc:'.$locale.':'.$slug,
                'entity_type' => 'doc',
                'entity_id' => $seq++,
                'public_id' => (string) ($page['id'] ?? $slug),
                'locale' => $locale,
                'title' => (string) ($page['title'] ?? ''),
                'body' => (string) ($page['plain_text'] ?? ''),
                'normalized_body' => (string) ($page['plain_text'] ?? ''),
                'popularity_score' => max(1, 1000 - (int) ($page['order'] ?? 100)),
                'updated_at_ts' => time(),
            ];
        }

        return $this->reindexService->reindex('docs_search', $locale, $docs);
    }

    /**
     * @return array<string, mixed>
     */
    public function loadManifest(): array
    {
        if (self::$memoryManifest !== null) {
            return self::$memoryManifest;
        }

        try {
            $cached = Redis::connection('cache')->command('get', [DocsManifestBuilder::REDIS_MANIFEST_KEY]);
            if (is_string($cached) && $cached !== '') {
                /** @var array<string, mixed> $decoded */
                $decoded = json_decode($cached, true, 512, JSON_THROW_ON_ERROR);
                self::$memoryManifest = $decoded;

                return $decoded;
            }
        } catch (Throwable) {
            // Fall through to pre-built artifact on disk.
        }

        $path = storage_path('app/shared/docs/manifest.json');
        if (is_file($path)) {
            $raw = file_get_contents($path);
            if (is_string($raw) && $raw !== '') {
                /** @var array<string, mixed> $decoded */
                $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
                self::$memoryManifest = $decoded;

                return $decoded;
            }
        }

        return ['build_hash' => '', 'locales' => [], 'navigation' => [], 'pages' => [], 'hreflang_by_id' => []];
    }
}
