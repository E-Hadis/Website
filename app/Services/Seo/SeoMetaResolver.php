<?php

declare(strict_types=1);

namespace App\Services\Seo;

final class SeoMetaResolver
{
    /**
     * Build canonical, published-only hreflang alternates, and robots directive (§4.5.2, §9.2, TASK-0509).
     *
     * @param  array<string, string>  $publishedLocalePaths  Map of locale => canonical relative path (e.g. ['tr' => '/tr/kuran/fatiha'])
     * @return array{
     *     canonical: string,
     *     robots: string,
     *     alternates: list<array{hreflang: string, href: string}>
     * }
     */
    public function resolve(string $baseUrl, string $canonicalPath, array $publishedLocalePaths = [], bool $noindex = false): array
    {
        $base = rtrim($baseUrl, '/');
        $cleanPath = '/'.ltrim(strtok($canonicalPath, '?') ?: '', '/');

        $alternates = [];
        ksort($publishedLocalePaths);
        foreach ($publishedLocalePaths as $locale => $path) {
            $cleanAlt = '/'.ltrim(strtok($path, '?') ?: '', '/');
            $alternates[] = [
                'hreflang' => strtolower($locale),
                'href' => $base.$cleanAlt,
            ];
        }

        if ($alternates !== []) {
            $defaultPath = $publishedLocalePaths['tr'] ?? $publishedLocalePaths['en'] ?? reset($publishedLocalePaths);
            $alternates[] = [
                'hreflang' => 'x-default',
                'href' => $base.'/'.ltrim(strtok((string) $defaultPath, '?') ?: '', '/'),
            ];
        }

        return [
            'canonical' => $base.$cleanPath,
            'robots' => $noindex ? 'noindex, follow' : 'index, follow',
            'alternates' => $alternates,
        ];
    }

    public function shouldNoindexPath(string $path): bool
    {
        $normalized = '/'.ltrim($path, '/');

        return preg_match('#^/[a-z]{2,3}/(ara|search|mealler/karsilastir|compare|hesap|account|yonetim|admin)(/|$)#i', $normalized) === 1;
    }
}
