<?php

declare(strict_types=1);

namespace App\Services\Seo;

use App\Services\Documentation\DocumentationService;
use App\Services\Slug\UrlBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * Sharded XML Sitemap builder (max 50,000 URLs per shard; published canonical URLs only; 0 SQL at runtime — TASK-0509).
 */
final class SitemapBuilder
{
    public const MAX_URLS_PER_SHARD = 50000;

    public const REDIS_PREFIX = 'eh:sitemap:v1:';

    public function __construct(
        private readonly UrlBuilder $urlBuilder,
        private readonly DocumentationService $docs,
    ) {}

    /**
     * @return array{shards: list<string>, total_urls: int, built_at: string}
     */
    public function build(?string $baseUrl = null, int $maxPerShard = self::MAX_URLS_PER_SHARD): array
    {
        $base = rtrim($baseUrl ?? (string) config('app.url', 'https://e-hadis.net'), '/');
        $outDir = storage_path('app/shared/sitemaps');
        if (! is_dir($outDir)) {
            mkdir($outDir, 0775, true);
        }

        $urls = [];

        // 1. Published canonical entity URLs via keyset pagination (excludes aliases, drafts, withdrawn).
        $conn = DB::connection('pgsql_direct');
        $localesById = $conn->table('locales')->pluck('code', 'id')->all();

        $lastId = 0;
        while (true) {
            $rows = $conn->table('localized_slugs')
                ->where('id', '>', $lastId)
                ->where('is_current', true)
                ->orderBy('id')
                ->limit(1000)
                ->get(['id', 'locale_id', 'entity_type', 'slug', 'created_at', 'hadith_id', 'surah_id', 'work_id', 'person_id', 'topic_id']);

            if ($rows->isEmpty()) {
                break;
            }

            foreach ($rows as $row) {
                $lastId = (int) $row->id;
                $locale = (string) ($localesById[(int) $row->locale_id] ?? '');
                if ($locale === '') {
                    continue;
                }

                // Skip withdrawn/draft hadiths or works when FK is set.
                if ($row->hadith_id !== null) {
                    $pubState = $conn->table('hadiths')->where('id', (int) $row->hadith_id)->value('publication_state');
                    if ($pubState !== 'published') {
                        continue;
                    }
                } elseif ($row->work_id !== null) {
                    $rights = $conn->table('works')->where('id', (int) $row->work_id)->value('rights_state');
                    if ($rights === 'withdrawn' || $rights === 'restricted') {
                        continue;
                    }
                }

                $path = $this->urlBuilder->buildWithSlug($locale, (string) $row->entity_type, (string) $row->slug);
                if (str_contains($path, '?')) {
                    continue;
                }

                $urls[] = [
                    'loc' => $base.$path,
                    'lastmod' => $row->created_at !== null ? substr((string) $row->created_at, 0, 10) : now()->toDateString(),
                ];
            }
        }

        // 2. Published documentation pages from allowlist manifest.
        $manifest = $this->docs->loadManifest();
        foreach (is_array($manifest['pages'] ?? null) ? $manifest['pages'] : [] as $locale => $pages) {
            if (! is_array($pages)) {
                continue;
            }
            $docsSeg = $locale === 'tr' ? 'dokumantasyon' : 'docs';
            foreach ($pages as $slug => $page) {
                $suffix = $slug === 'index' ? '' : '/'.$slug;
                $urls[] = [
                    'loc' => $base.'/'.$locale.'/'.$docsSeg.$suffix,
                    'lastmod' => now()->toDateString(),
                ];
            }
        }

        // 3. Emit sharded urlset XML files + master sitemapindex.
        $shards = [];
        $chunks = $urls === [] ? [[]] : array_chunk($urls, max(1, $maxPerShard));
        $builtDate = now()->toDateString();

        foreach ($chunks as $idx => $chunk) {
            $shardName = 'content-'.($idx + 1);
            $xml = $this->renderUrlSetXml($chunk);
            $this->persistXml($outDir.'/'.$shardName.'.xml', self::REDIS_PREFIX.$shardName, $xml);
            $shards[] = $shardName;
        }

        $indexXml = $this->renderIndexXml($base, $shards, $builtDate);
        $this->persistXml($outDir.'/index.xml', self::REDIS_PREFIX.'index', $indexXml);

        return [
            'shards' => $shards,
            'total_urls' => count($urls),
            'built_at' => now()->toIso8601String(),
        ];
    }

    public function getXml(string $name): ?string
    {
        if (! preg_match('/^(index|content-\d+)$/', $name)) {
            return null;
        }

        try {
            $cached = Redis::connection('cache')->command('get', [self::REDIS_PREFIX.$name]);
            if (is_string($cached) && $cached !== '') {
                return $cached;
            }
        } catch (Throwable) {
        }

        $file = storage_path('app/shared/sitemaps/'.$name.'.xml');
        if (is_file($file)) {
            $raw = file_get_contents($file);

            return is_string($raw) ? $raw : null;
        }

        return null;
    }

    /**
     * @param  list<array{loc: string, lastmod: string}>  $entries
     */
    private function renderUrlSetXml(array $entries): string
    {
        $lines = ['<?xml version="1.0" encoding="UTF-8"?>', '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'];
        foreach ($entries as $e) {
            $loc = htmlspecialchars($e['loc'], ENT_XML1 | ENT_QUOTES, 'UTF-8');
            $mod = htmlspecialchars($e['lastmod'], ENT_XML1 | ENT_QUOTES, 'UTF-8');
            $lines[] = "  <url><loc>{$loc}</loc><lastmod>{$mod}</lastmod></url>";
        }
        $lines[] = '</urlset>';

        return implode("\n", $lines)."\n";
    }

    /**
     * @param  list<string>  $shards
     */
    private function renderIndexXml(string $base, array $shards, string $lastmod): string
    {
        $lines = ['<?xml version="1.0" encoding="UTF-8"?>', '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'];
        foreach ($shards as $shard) {
            $loc = htmlspecialchars("{$base}/sitemaps/{$shard}.xml", ENT_XML1 | ENT_QUOTES, 'UTF-8');
            $lines[] = "  <sitemap><loc>{$loc}</loc><lastmod>{$lastmod}</lastmod></sitemap>";
        }
        $lines[] = '</sitemapindex>';

        return implode("\n", $lines)."\n";
    }

    private function persistXml(string $path, string $redisKey, string $xml): void
    {
        $tmp = $path.'.tmp.'.bin2hex(random_bytes(4));
        file_put_contents($tmp, $xml);
        rename($tmp, $path);

        try {
            Redis::connection('cache')->command('set', [$redisKey, $xml]);
        } catch (Throwable) {
        }
    }
}
