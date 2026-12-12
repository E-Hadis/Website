<?php

declare(strict_types=1);

namespace App\Services\Slug;

use App\Services\ReadModel\CacheKey;
use App\Services\ReadModel\ReadModelStore;
use Illuminate\Support\Facades\DB;

final class SlugResolver
{
    public function __construct(
        private readonly SlugNormalizer $normalizer,
        private readonly ReadModelStore $store,
        private readonly UrlBuilder $urlBuilder,
    ) {}

    /**
     * @param  array<int|string, string|int>  $subSegments
     */
    public function resolve(
        string $localeCode,
        string $entityType,
        string $rawSlug,
        array $subSegments = [],
    ): SlugResolution {
        $locale = strtolower(trim($localeCode));
        $normalized = $this->normalizer->normalize($rawSlug, $locale);

        $slugKey = CacheKey::slug($locale, $entityType, $normalized);
        $negativeKey = CacheKey::slugNegative($locale, $entityType, $normalized);

        $cached = $this->store->atomicReadDirect($slugKey, $negativeKey);

        if ($cached->isNegativeHit()) {
            return SlugResolution::notFound();
        }

        $payloadJson = null;
        if ($cached->isHit() && $cached->body !== '') {
            $payloadJson = $cached->body;
        } else {
            $payloadJson = $this->recoverFromSnapshotOrNegative($locale, $entityType, $normalized, $slugKey, $negativeKey);
        }

        if ($payloadJson === null) {
            return SlugResolution::notFound();
        }

        $data = json_decode($payloadJson, true);
        if (! is_array($data)) {
            return SlugResolution::notFound();
        }

        $entityId = (int) ($data['entity_id'] ?? 0);
        $publicId = (string) ($data['public_id'] ?? '');
        $canonicalSlug = (string) ($data['canonical_slug'] ?? '');
        $isAlias = (bool) ($data['is_alias'] ?? false);
        $status = (string) ($data['status'] ?? 'published');
        $revision = (int) ($data['revision'] ?? 1);

        if ($status !== 'published') {
            return SlugResolution::withdrawn($entityId, $publicId, $revision);
        }

        if ($isAlias || $canonicalSlug !== $normalized) {
            $redirectUrl = $this->urlBuilder->buildWithSlug($locale, $entityType, $canonicalSlug, $subSegments);

            return SlugResolution::redirect($entityId, $publicId, $canonicalSlug, $redirectUrl, $revision);
        }

        return SlugResolution::found($entityId, $publicId, $canonicalSlug, $revision);
    }

    private function recoverFromSnapshotOrNegative(
        string $locale,
        string $entityType,
        string $normalizedSlug,
        string $slugKey,
        string $negativeKey,
    ): ?string {
        $token = $this->store->acquireLock($slugKey);
        if ($token === null) {
            usleep(random_int(30_000, 90_000));
            $retry = $this->store->atomicReadDirect($slugKey, $negativeKey);

            return $retry->isHit() ? $retry->body : null;
        }

        try {
            $secondCheck = $this->store->atomicReadDirect($slugKey, $negativeKey);
            if ($secondCheck->isNegativeHit()) {
                return null;
            }
            if ($secondCheck->isHit() && $secondCheck->body !== '') {
                return $secondCheck->body;
            }

            $slugId = DB::connection('pgsql')
                ->table('localized_slugs as ls')
                ->join('locales as l', 'l.id', '=', 'ls.locale_id')
                ->where('l.code', $locale)
                ->where('ls.entity_type', $entityType)
                ->where('ls.normalized_slug', $normalizedSlug)
                ->value('ls.id');

            if ($slugId === null) {
                $this->store->putDirectNegative($negativeKey);

                return null;
            }

            $snapRow = DB::connection('pgsql')
                ->table('read_model_heads as h')
                ->join('read_model_snapshots as s', 's.id', '=', 'h.snapshot_id')
                ->where('h.entity_type', 'slug')
                ->where('h.entity_id', (int) $slugId)
                ->where('h.locale', $locale)
                ->where('h.projection_kind', $entityType)
                ->first(['h.published_revision', 'h.status', 's.body_or_uri', 's.etag', 's.content_digest']);

            if ($snapRow === null) {
                $this->store->putDirectNegative($negativeKey);

                return null;
            }

            $body = (string) $snapRow->body_or_uri;
            $this->store->putDirectMonotonic(
                key: $slugKey,
                negativeKey: $negativeKey,
                body: $body,
                etag: (string) $snapRow->etag,
                contentDigest: (string) $snapRow->content_digest,
                revision: (int) $snapRow->published_revision,
            );

            return $body;
        } finally {
            $this->store->safeUnlock($slugKey, $token);
        }
    }
}
