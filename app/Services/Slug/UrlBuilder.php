<?php

declare(strict_types=1);

namespace App\Services\Slug;

use App\Services\ReadModel\ReadModelStore;
use InvalidArgumentException;

final class UrlBuilder
{
    public function __construct(
        private readonly RouteDictionary $dictionary,
        private readonly ReadModelStore $store,
    ) {}

    /**
     * Build a canonical query-string-free entity path from cached URL dictionary or stable ID fallback.
     *
     * @param  array<int|string, string|int>  $subSegments
     */
    public function entity(
        string $localeCode,
        string $entityType,
        int $entityId,
        ?string $publicId = null,
        array $subSegments = [],
    ): string {
        $locale = strtolower(trim($localeCode));
        $resource = $this->dictionary->segmentFor($locale, $entityType);
        $tail = $this->formatSubSegments($subSegments);

        $urlsPayload = $this->store->atomicReadFull($entityType, $entityId, 'global', 'urls');
        if ($urlsPayload->isHit() && $urlsPayload->body !== '') {
            $decoded = json_decode($urlsPayload->body, true);
            if (is_array($decoded)) {
                $status = (string) ($decoded['status'] ?? 'published');
                $urlsMap = $decoded['urls'] ?? [];
                if ($status === 'published' && is_array($urlsMap) && isset($urlsMap[$locale]['slug'])) {
                    $slug = rawurlencode((string) $urlsMap[$locale]['slug']);
                    $path = "/{$locale}/{$resource}/{$slug}".$tail;
                    $this->assertNoQueryString($path);

                    return $path;
                }

                if ($publicId === null && isset($decoded['public_id']) && is_string($decoded['public_id'])) {
                    $publicId = $decoded['public_id'];
                }
            }
        }

        $fallbackId = $publicId !== null && $publicId !== '' ? rawurlencode($publicId) : (string) $entityId;
        $fallback = "/{$locale}/{$resource}/id/{$fallbackId}".$tail;
        $this->assertNoQueryString($fallback);

        return $fallback;
    }

    /**
     * @param  array<int|string, string|int>  $subSegments
     */
    public function buildWithSlug(
        string $localeCode,
        string $entityType,
        string $slug,
        array $subSegments = [],
    ): string {
        $locale = strtolower(trim($localeCode));
        $resource = $this->dictionary->segmentFor($locale, $entityType);
        $encodedSlug = rawurlencode($slug);
        $path = "/{$locale}/{$resource}/{$encodedSlug}".$this->formatSubSegments($subSegments);
        $this->assertNoQueryString($path);

        return $path;
    }

    /**
     * @param  array<int|string, string|int>  $subSegments
     */
    private function formatSubSegments(array $subSegments): string
    {
        if ($subSegments === []) {
            return '';
        }

        $parts = [];
        foreach ($subSegments as $segment) {
            $str = trim((string) $segment);
            if ($str === '') {
                continue;
            }
            if (str_contains($str, '?') || str_contains($str, '#')) {
                throw new InvalidArgumentException("Sub-segment [{$str}] cannot contain query strings or fragments.");
            }
            $parts[] = rawurlencode($str);
        }

        return $parts !== [] ? '/'.implode('/', $parts) : '';
    }

    private function assertNoQueryString(string $path): void
    {
        if (str_contains($path, '?')) {
            throw new InvalidArgumentException("Generated URL [{$path}] violates query-string prohibition.");
        }
    }
}
