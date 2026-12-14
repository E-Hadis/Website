<?php

declare(strict_types=1);

namespace App\Services\Slug;

use Illuminate\Support\Facades\DB;

final class RedirectResolver
{
    public function __construct(
        private readonly SlugResolver $slugResolver,
        private readonly UrlBuilder $urlBuilder,
    ) {}

    /**
     * Resolve a localized slug into HTTP 200 (current canonical), single-hop HTTP 301 (alias or entity_redirects merge,
     * preserving optional verse suffix like '2'), HTTP 410 (withdrawn/tombstone), or HTTP 404.
     *
     * @return array{status: int, entity_id?: int, location?: string}
     */
    public function resolve(string $locale, string $entityType, string $rawSlug, ?string $suffix = null): array
    {
        if ($rawSlug === '' || str_contains($rawSlug, '..') || str_contains($rawSlug, '/') || preg_match('/[\x00-\x1F\x7F]/', $rawSlug) === 1) {
            return ['status' => 404];
        }

        $subSegments = ($suffix !== null && $suffix !== '') ? [ltrim($suffix, '/')] : [];

        try {
            $resolution = $this->slugResolver->resolve($locale, $entityType, $rawSlug, $subSegments);
        } catch (InvalidSlugException) {
            return ['status' => 404];
        }

        if ($resolution->status === 'withdrawn') {
            return ['status' => 410];
        }

        if ($resolution->status === 'not_found') {
            return ['status' => 404];
        }

        if ($resolution->status === 'redirect') {
            return [
                'status' => 301,
                'entity_id' => (int) $resolution->entityId,
                'location' => (string) $resolution->redirectUrl,
            ];
        }

        return [
            'status' => 200,
            'entity_id' => (int) $resolution->entityId,
        ];
    }

    /**
     * Resolve an entity_redirects merge record into a single-hop 301 canonical URL when applicable.
     *
     * @return array{status: int, entity_id?: int, location?: string}|null
     */
    public function resolveEntityMerge(string $locale, string $entityType, int $entityId, ?string $suffix = null): ?array
    {
        $conn = DB::connection('pgsql_direct');
        $redirect = $conn->table('entity_redirects')
            ->where('entity_type', $entityType)
            ->where('from_id', $entityId)
            ->first(['to_id', 'http_status']);

        if ($redirect === null) {
            return null;
        }

        $fkCol = SlugTargetStatusResolver::ENTITY_FK_COLUMNS[$entityType] ?? null;
        $localeId = (int) $conn->table('locales')->where('code', strtolower(trim($locale)))->value('id');
        if ($fkCol === null || $localeId === 0) {
            return null;
        }

        $toSlug = $conn->table('localized_slugs')
            ->where('locale_id', $localeId)
            ->where('entity_type', $entityType)
            ->where($fkCol, (int) $redirect->to_id)
            ->where('is_current', true)
            ->value('slug');

        if (! is_string($toSlug) || $toSlug === '') {
            return null;
        }

        $subSegments = ($suffix !== null && $suffix !== '') ? [ltrim($suffix, '/')] : [];

        return [
            'status' => (int) ($redirect->http_status ?? 301),
            'entity_id' => (int) $redirect->to_id,
            'location' => $this->urlBuilder->buildWithSlug($locale, $entityType, $toSlug, $subSegments),
        ];
    }
}
