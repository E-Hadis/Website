<?php

declare(strict_types=1);

namespace App\Services\Documentation;

use Illuminate\Support\Facades\Redis;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Throwable;

final class DocsManifestBuilder
{
    public const REDIS_MANIFEST_KEY = 'eh:docs:v1:manifest';

    public function __construct(
        private readonly MarkdownRenderer $renderer = new MarkdownRenderer,
    ) {}

    /**
     * Build allowlisted documentation manifest from resources/docs/{locale}/*.md.
     * Enforces: no symlink escape, required front matter, unique (locale, slug), draft exclusion.
     *
     * @return array{
     *     build_hash: string,
     *     built_at: string,
     *     locales: list<string>,
     *     navigation: array<string, mixed>,
     *     pages: array<string, array<string, array<string, mixed>>>,
     *     hreflang_by_id: array<string, array<string, string>>
     * }
     */
    public function build(?string $docsRoot = null, ?string $outputPath = null): array
    {
        $root = realpath($docsRoot ?? resource_path('docs'));
        if ($root === false || ! is_dir($root)) {
            throw new RuntimeException('Documentation root directory does not exist.');
        }

        $pages = [];
        $navigation = [];
        $hreflangById = [];
        $locales = [];

        $entries = scandir($root) ?: [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $localeDir = $root.DIRECTORY_SEPARATOR.$entry;
            if (! is_dir($localeDir) || ! preg_match('/^[a-z]{2,3}$/', $entry)) {
                continue;
            }

            $realLocaleDir = realpath($localeDir);
            if ($realLocaleDir === false || ! str_starts_with($realLocaleDir, $root)) {
                throw new RuntimeException("Symlink escape detected for locale directory [{$entry}].");
            }

            $locales[] = $entry;
            $pages[$entry] = [];

            $navFile = $realLocaleDir.DIRECTORY_SEPARATOR.'navigation.json';
            if (is_file($navFile)) {
                $navRaw = file_get_contents($navFile);
                $navigation[$entry] = is_string($navRaw) ? json_decode($navRaw, true, 512, JSON_THROW_ON_ERROR) : [];
            }

            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($realLocaleDir));
            /** @var SplFileInfo $file */
            foreach ($iterator as $file) {
                if (! $file->isFile() || strtolower($file->getExtension()) !== 'md') {
                    continue;
                }

                $realFile = realpath($file->getPathname());
                if ($realFile === false || ! str_starts_with($realFile, $realLocaleDir)) {
                    throw new RuntimeException("Symlink escape detected for file [{$file->getPathname()}].");
                }

                $raw = file_get_contents($realFile);
                if ($raw === false) {
                    throw new RuntimeException("Unable to read markdown file [{$realFile}].");
                }

                $rendered = $this->renderer->render($raw);
                $fm = $rendered['front_matter'];

                $status = strtolower($fm['status'] ?? 'draft');
                if ($status !== 'published') {
                    // Draft or unpublished docs are strictly excluded from allowlist manifest and search index (§9.3).
                    continue;
                }

                $id = trim($fm['id'] ?? '');
                $title = trim($fm['title'] ?? '');
                if ($id === '' || $title === '') {
                    throw new RuntimeException("Missing required front matter (id/title) in [{$realFile}].");
                }

                $relative = str_replace('\\', '/', substr($realFile, strlen($realLocaleDir) + 1));
                $derivedSlug = preg_replace('/\.md$/i', '', $relative) ?? $relative;
                $slug = trim($fm['slug'] ?? $derivedSlug, '/');

                if (isset($pages[$entry][$slug])) {
                    throw new RuntimeException("Duplicate documentation slug [{$entry}:{$slug}].");
                }

                $contentHash = hash('sha256', $rendered['html'].'|'.$title.'|'.$id);
                $pages[$entry][$slug] = [
                    'id' => $id,
                    'locale' => $entry,
                    'slug' => $slug,
                    'title' => $title,
                    'description' => $fm['description'] ?? '',
                    'order' => (int) ($fm['order'] ?? 100),
                    'dir' => $entry === 'ar' ? 'rtl' : 'ltr',
                    'html' => $rendered['html'],
                    'plain_text' => $rendered['plain_text'],
                    'toc' => $rendered['toc'],
                    'etag' => '"docs-'.substr($contentHash, 0, 16).'"',
                    'content_hash' => $contentHash,
                ];

                $hreflangById[$id][$entry] = $slug;
            }
        }

        sort($locales);
        $buildHash = substr(hash('sha256', json_encode($pages, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)), 0, 16);

        $manifest = [
            'build_hash' => $buildHash,
            'built_at' => now()->toIso8601String(),
            'locales' => $locales,
            'navigation' => $navigation,
            'pages' => $pages,
            'hreflang_by_id' => $hreflangById,
        ];

        $targetPath = $outputPath ?? storage_path('app/shared/docs/manifest.json');
        $dir = dirname($targetPath);
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $json = json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $tmp = $targetPath.'.tmp.'.bin2hex(random_bytes(4));
        file_put_contents($tmp, $json);
        rename($tmp, $targetPath);

        try {
            Redis::connection('cache')->command('set', [self::REDIS_MANIFEST_KEY, $json]);
        } catch (Throwable) {
            // Disk manifest remains authoritative if Redis is temporarily unavailable.
        }

        return $manifest;
    }
}
